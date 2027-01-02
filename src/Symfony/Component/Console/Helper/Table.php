<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Helper;

use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;
use Symfony\Component\Console\Formatter\WrappableOutputFormatterInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Terminal;

/**
 * Provides helpers to display a table.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Саша Стаменковић <umpirsky@gmail.com>
 * @author Abdellatif Ait boudad <a.aitboudad@gmail.com>
 * @author Max Grigorian <maxakawizard@gmail.com>
 * @author Dany Maillard <danymaillard93b@gmail.com>
 */
class Table
{
    private const SEPARATOR_TOP = 0;
    private const SEPARATOR_TOP_BOTTOM = 1;
    private const SEPARATOR_MID = 2;
    private const SEPARATOR_BOTTOM = 3;
    private const BORDER_OUTSIDE = 0;
    private const BORDER_INSIDE = 1;
    private const DISPLAY_ORIENTATION_DEFAULT = 'default';
    private const DISPLAY_ORIENTATION_HORIZONTAL = 'horizontal';
    private const DISPLAY_ORIENTATION_VERTICAL = 'vertical';

    private ?string $headerTitle = null;
    private ?string $footerTitle = null;
    private array $headers = [];
    private array $rows = [];
    private array $effectiveColumnWidths = [];
    private int $numberOfColumns;
    private TableStyle $style;
    private array $columnStyles = [];
    private array $columnWidths = [];
    private array $configuredColumnWidths = [];
    private array $columnMaxWidths = [];
    private array $optionalColumns = [];
    private ?int $maxWidth = null;
    private array $renderedLines = [];
    private array $tagStyles = [];
    private ?\WeakMap $cellLines = null;
    private string $displayOrientation = self::DISPLAY_ORIENTATION_DEFAULT;

    private static array $styles;

    public function __construct(
        private OutputInterface $output,
    ) {
        self::$styles ??= self::initStyles();

        $this->setStyle('default');
    }

    /**
     * Sets a style definition.
     */
    public static function setStyleDefinition(string $name, TableStyle $style): void
    {
        self::$styles ??= self::initStyles();

        self::$styles[$name] = $style;
    }

    /**
     * Gets a style definition by name.
     */
    public static function getStyleDefinition(string $name): TableStyle
    {
        self::$styles ??= self::initStyles();

        return self::$styles[$name] ?? throw new InvalidArgumentException(\sprintf('Style "%s" is not defined.', $name));
    }

    /**
     * Sets table style.
     *
     * @return $this
     */
    public function setStyle(TableStyle|string $name): static
    {
        $this->style = $this->resolveStyle($name);

        return $this;
    }

    /**
     * Gets the current table style.
     */
    public function getStyle(): TableStyle
    {
        return $this->style;
    }

    /**
     * Sets table column style.
     *
     * @param TableStyle|string $name The style name or a TableStyle instance
     *
     * @return $this
     */
    public function setColumnStyle(int $columnIndex, TableStyle|string $name): static
    {
        $this->columnStyles[$columnIndex] = $this->resolveStyle($name);

        return $this;
    }

    /**
     * Gets the current style for a column.
     *
     * If style was not set, it returns the global table style.
     */
    public function getColumnStyle(int $columnIndex): TableStyle
    {
        return $this->columnStyles[$columnIndex] ?? $this->getStyle();
    }

    /**
     * Sets the minimum width of a column.
     *
     * @return $this
     */
    public function setColumnWidth(int $columnIndex, int $width): static
    {
        $this->columnWidths[$columnIndex] = $width;
        $this->configuredColumnWidths[$columnIndex] = $width;

        return $this;
    }

    /**
     * Sets the minimum width of all columns.
     *
     * @return $this
     */
    public function setColumnWidths(array $widths): static
    {
        $this->columnWidths = [];
        $this->configuredColumnWidths = [];
        foreach ($widths as $index => $width) {
            $this->setColumnWidth($index, $width);
        }

        return $this;
    }

    /**
     * Sets the maximum width of a column.
     *
     * Any cell within this column which contents exceeds the specified width will be wrapped into multiple lines, while
     * formatted strings are preserved.
     *
     * @return $this
     */
    public function setColumnMaxWidth(int $columnIndex, int $width): static
    {
        if (!$this->output->getFormatter() instanceof WrappableOutputFormatterInterface) {
            throw new \LogicException(\sprintf('Setting a maximum column width is only supported when using a "%s" formatter, got "%s".', WrappableOutputFormatterInterface::class, get_debug_type($this->output->getFormatter())));
        }

        $this->columnMaxWidths[$columnIndex] = $width;

        return $this;
    }

    /**
     * Sets the zero-based indices of columns that may be hidden to fit the table width.
     *
     * Required columns are always shown. Optional columns are kept from left to right as space permits.
     * Only StreamOutput connected to a terminal detects the width automatically.
     * With SymfonyStyle, use $io->createTable() or pass an explicit width.
     *
     * @param int[] $columns
     *
     * @return $this
     */
    public function setOptionalColumns(array $columns, ?int $maxWidth = null): static
    {
        foreach ($columns as $column) {
            if (!\is_int($column) || $column < 0) {
                throw new InvalidArgumentException('Optional column indices must be non-negative integers.');
            }
        }

        if (null !== $maxWidth && $maxWidth < 1) {
            throw new InvalidArgumentException('The maximum table width must be positive or null.');
        }

        $this->optionalColumns = array_fill_keys($columns, true);
        $this->maxWidth = $maxWidth;

        return $this;
    }

    /**
     * @return $this
     */
    public function setHeaders(array $headers): static
    {
        $headers = array_values($headers);
        if ($headers && !\is_array($headers[0])) {
            $headers = [$headers];
        }

        $this->headers = \array_map(static fn ($row) => \is_array($row) ? array_values($row) : $row, $headers);

        return $this;
    }

    /**
     * @return $this
     */
    public function setRows(array $rows): static
    {
        $this->rows = [];

        return $this->addRows($rows);
    }

    /**
     * @return $this
     */
    public function addRows(array $rows): static
    {
        foreach ($rows as $row) {
            $this->addRow($row);
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function addRow(TableSeparator|array $row): static
    {
        if ($row instanceof TableSeparator) {
            $this->rows[] = $row;

            return $this;
        }

        $this->rows[] = array_values($row);

        return $this;
    }

    /**
     * Adds a row to the table, and re-renders the table.
     *
     * @return $this
     */
    public function appendRow(TableSeparator|array $row): static
    {
        $output = $this->output;
        if (!$output instanceof ConsoleSectionOutput) {
            throw new RuntimeException(\sprintf('Output should be an instance of "%s" when calling "%s".', ConsoleSectionOutput::class, __METHOD__));
        }

        if (!$output->isDecorated()) {
            $this->addRow($row);
            $this->render();

            return $this;
        }

        $previous = $this->renderedLines;
        if ($previous && !str_ends_with($output->getContent(), implode('', $previous))) {
            // the section was cleared or written to since the table was rendered: keep its content and render the whole table again
            $previous = [];
        }

        $this->addRow($row);
        $lines = $this->renderLines();

        // Only rewrite the lines after the part both renderings have in common.
        // While no column gets wider, that is just the bottom border, so lines that scrolled out of the terminal, which can't be cleared, are not touched.
        $common = 0;
        $max = min(\count($previous), \count($lines));
        while ($common < $max && $previous[$common] === $lines[$common]) {
            ++$common;
        }

        if (\count($previous) > $common) {
            $output->clear(\count($previous) - $common);
        }
        $output->write(implode('', \array_slice($lines, $common)), false, OutputInterface::OUTPUT_RAW);
        $this->renderedLines = $lines;

        return $this;
    }

    /**
     * @return $this
     */
    public function setRow(int|string $column, array $row): static
    {
        $this->rows[$column] = array_values($row);

        return $this;
    }

    /**
     * @return $this
     */
    public function setHeaderTitle(?string $title): static
    {
        $this->headerTitle = $title;

        return $this;
    }

    /**
     * @return $this
     */
    public function setFooterTitle(?string $title): static
    {
        $this->footerTitle = $title;

        return $this;
    }

    /**
     * @return $this
     */
    public function setHorizontal(bool $horizontal = true): static
    {
        $this->displayOrientation = $horizontal ? self::DISPLAY_ORIENTATION_HORIZONTAL : self::DISPLAY_ORIENTATION_DEFAULT;

        return $this;
    }

    /**
     * @return $this
     */
    public function setVertical(bool $vertical = true): static
    {
        $this->displayOrientation = $vertical ? self::DISPLAY_ORIENTATION_VERTICAL : self::DISPLAY_ORIENTATION_DEFAULT;

        return $this;
    }

    /**
     * Renders table to output.
     *
     * Example:
     *
     *     +---------------+-----------------------+------------------+
     *     | ISBN          | Title                 | Author           |
     *     +---------------+-----------------------+------------------+
     *     | 99921-58-10-7 | Divine Comedy         | Dante Alighieri  |
     *     | 9971-5-0210-0 | A Tale of Two Cities  | Charles Dickens  |
     *     | 960-425-059-0 | The Lord of the Rings | J. R. R. Tolkien |
     *     +---------------+-----------------------+------------------+
     */
    public function render(): void
    {
        if ($this->output instanceof ConsoleSectionOutput && $this->output->isDecorated()) {
            // remember the lines on screen, so that appendRow() can rewrite only the ones that change
            $lines = $this->renderLines();
            $this->output->write(implode('', $lines), false, OutputInterface::OUTPUT_RAW);
            $this->renderedLines = $lines;

            return;
        }

        if (null === $maxWidth = $this->getMaxWidth()) {
            $this->doRender(null);
        } else {
            (clone $this)->doRender($maxWidth);
        }
    }

    private function getMaxWidth(): ?int
    {
        if (!$this->optionalColumns) {
            return null;
        }

        return $this->maxWidth ?? ($this->output instanceof StreamOutput && stream_isatty($this->output->getStream()) ? (new Terminal())->getWidth() : null);
    }

    private function doRender(?int $maxWidth): void
    {
        $divider = new TableSeparator();
        $isCellWithColspan = static fn ($cell) => $cell instanceof TableCell && $cell->getColspan() >= 2;

        $horizontal = self::DISPLAY_ORIENTATION_HORIZONTAL === $this->displayOrientation;
        $vertical = self::DISPLAY_ORIENTATION_VERTICAL === $this->displayOrientation;

        $rows = [];
        if ($horizontal) {
            foreach ($this->headers[0] ?? [] as $i => $header) {
                $rows[$i] = [$this->closeStyles($header)];
                foreach ($this->rows as $row) {
                    if ($row instanceof TableSeparator) {
                        continue;
                    }
                    if (isset($row[$i])) {
                        $rows[$i][] = $this->closeStyles($row[$i]);
                    } elseif ($isCellWithColspan($rows[$i][0])) {
                        // Noop, there is a "title"
                    } else {
                        $rows[$i][] = null;
                    }
                }
            }
        } elseif ($vertical) {
            $formatter = $this->output->getFormatter();
            $headers = \array_map($this->closeStyles(...), $this->headers[0] ?? []);
            $maxHeaderLength = array_reduce($headers, static fn ($max, $header) => max($max, Helper::width(Helper::removeDecoration($formatter, $header))), 0);

            foreach ($this->rows as $row) {
                if ($row instanceof TableSeparator) {
                    continue;
                }

                if ($rows) {
                    $rows[] = [$divider];
                }

                $containsColspan = false;
                foreach ($row as $cell) {
                    if ($containsColspan = $isCellWithColspan($cell)) {
                        break;
                    }
                }

                $maxRows = max(\count($headers), \count($row));
                for ($i = 0; $i < $maxRows; ++$i) {
                    $cell = (string) $this->closeStyles($row[$i] ?? '');

                    foreach ($this->splitCellLines($cell) as $idx => $part) {
                        if ($headers && !$containsColspan) {
                            if (0 === $idx) {
                                $rows[] = [\sprintf(
                                    '<comment>%s%s</>: %s',
                                    str_repeat(' ', $maxHeaderLength - Helper::width(Helper::removeDecoration($formatter, $headers[$i] ?? ''))),
                                    OutputFormatter::escapeTrailingBackslash($headers[$i] ?? ''),
                                    $part
                                )];
                            } else {
                                $rows[] = [\sprintf(
                                    '%s  %s',
                                    str_pad('', $maxHeaderLength, ' ', \STR_PAD_LEFT),
                                    $part
                                )];
                            }
                        } elseif ('' !== $cell) {
                            $rows[] = [$part];
                        }
                    }
                }
            }
        } else {
            $closeStyles = $this->closeStyles(...);
            $rows = \array_map(static fn ($row) => $row instanceof TableSeparator ? $row : \array_map($closeStyles, $row), array_merge($this->headers, [$divider], array_values($this->rows)));
        }

        $this->calculateNumberOfColumns($rows);

        $hidden = [];
        if (null !== $maxWidth && $this->numberOfColumns) {
            $hidden = array_intersect_key(array_flip(range(0, $this->numberOfColumns - 1)), $this->optionalColumns);
            foreach (array_keys($hidden) as $column) {
                unset($hidden[$column]);
                foreach ((clone $this)->buildLines($rows, $hidden, $divider) as $line) {
                    if (Helper::width(Helper::removeDecoration($this->output->getFormatter(), $line)) > $maxWidth) {
                        $hidden[$column] = true;
                        break;
                    }
                }
            }

            if (\count($hidden) === $this->numberOfColumns) {
                return;
            }
        }

        foreach ($this->buildLines($rows, $hidden, $divider) as $line) {
            if (null !== $line) {
                $this->output->writeln($line);
            }
        }

        $this->cleanup();
    }

    /**
     * @return iterable<string|null>
     */
    private function buildLines(array $rows, array $hidden, TableSeparator $divider): iterable
    {
        $horizontal = self::DISPLAY_ORIENTATION_HORIZONTAL === $this->displayOrientation;
        $vertical = self::DISPLAY_ORIENTATION_VERTICAL === $this->displayOrientation;
        $rowGroups = $this->prepareRows($rows, $hidden);

        $isMarkdown = self::$styles['markdown'] === $this->style;
        // a markdown table must start with a header row, so one is added when the table has none
        $needsMarkdownHeader = $isMarkdown && ($horizontal || $vertical || !array_filter($this->headers));
        $isHeader = !$horizontal;
        $isFirstRow = $horizontal;
        // a title would break the delimiter row of a markdown table
        $hasTitle = (bool) $this->headerTitle && !$isMarkdown;
        $previousRow = null;
        $pendingSeparators = 0;

        foreach ($rowGroups as $rowGroup) {
            $isHeaderSeparatorRendered = false;

            foreach ($rowGroup as $row) {
                if ($divider === $row) {
                    $isHeader = false;
                    // the delimiter row of a markdown table is written after its first header row
                    $isFirstRow = !$isMarkdown;

                    continue;
                }

                if ($row instanceof TableSeparator) {
                    if ($isMarkdown && !$vertical) {
                        // markdown has no separators between rows and would show one as a row of dashes
                        continue;
                    }

                    // defer rendering until the row below is known, to align crossings with it
                    ++$pendingSeparators;

                    continue;
                }

                if (!$row) {
                    continue;
                }

                if ($needsMarkdownHeader) {
                    yield $this->renderRow(array_fill(0, $this->numberOfColumns, ''), $this->style->getCellHeaderFormat());
                    yield $this->renderRowSeparator(self::SEPARATOR_TOP_BOTTOM);
                    $needsMarkdownHeader = false;
                    $isFirstRow = false;
                }

                for (; $pendingSeparators > 0; --$pendingSeparators) {
                    yield $this->renderRowSeparator(self::SEPARATOR_MID, null, null, $previousRow, $row);
                }

                if ($isHeader && !$isHeaderSeparatorRendered && $this->style->displayOutsideBorder()) {
                    yield $this->renderRowSeparator(
                        self::SEPARATOR_TOP,
                        $hasTitle ? $this->headerTitle : null,
                        $hasTitle ? $this->style->getHeaderTitleFormat() : null,
                        null,
                        $row
                    );
                    $hasTitle = false;
                    $isHeaderSeparatorRendered = true;
                }

                if ($isFirstRow) {
                    yield $this->renderRowSeparator(
                        $horizontal || !array_filter($this->headers) ? self::SEPARATOR_TOP : self::SEPARATOR_TOP_BOTTOM,
                        $hasTitle ? $this->headerTitle : null,
                        $hasTitle ? $this->style->getHeaderTitleFormat() : null,
                        $previousRow,
                        $row
                    );
                    $isFirstRow = false;
                    $hasTitle = false;
                }

                if ($vertical) {
                    $isHeader = false;
                    $isFirstRow = false;
                }

                if ($horizontal) {
                    yield $this->renderRow($row, $this->style->getCellRowFormat(), $this->style->getCellHeaderFormat());
                } else {
                    yield $this->renderRow($row, $isHeader ? $this->style->getCellHeaderFormat() : $this->style->getCellRowFormat());
                }

                if ($isMarkdown && $isHeader) {
                    // a markdown table has a single header row, so the next header rows are rendered as body rows
                    yield $this->renderRowSeparator(self::SEPARATOR_TOP_BOTTOM);
                    $isHeader = false;
                }

                $previousRow = $row;
            }
        }

        for (; $pendingSeparators > 0; --$pendingSeparators) {
            yield $this->renderRowSeparator(self::SEPARATOR_MID, null, null, $previousRow);
        }

        if ($this->getStyle()->displayOutsideBorder()) {
            yield $this->renderRowSeparator(self::SEPARATOR_BOTTOM, $this->footerTitle, $this->style->getFooterTitleFormat(), $previousRow);
        }
    }

    /**
     * Renders horizontal header separator.
     *
     * Example:
     *
     *     +-----+-----------+-------+
     */
    private function renderRowSeparator(int $type = self::SEPARATOR_MID, ?string $title = null, ?string $titleFormat = null, ?array $rowAbove = null, ?array $rowBelow = null): ?string
    {
        if (!$count = $this->numberOfColumns) {
            return null;
        }

        $borders = $this->style->getBorderChars();
        if (!$borders[0] && !$borders[2] && !$this->style->getCrossingChar()) {
            return null;
        }

        $crossings = $this->style->getCrossingChars();
        if (self::SEPARATOR_MID === $type) {
            [$horizontal, $leftChar, $midChar, $rightChar] = [$borders[2], $crossings[8], $crossings[0], $crossings[4]];
        } elseif (self::SEPARATOR_TOP === $type) {
            [$horizontal, $leftChar, $midChar, $rightChar] = [$borders[0], $crossings[1], $crossings[2], $crossings[3]];
        } elseif (self::SEPARATOR_TOP_BOTTOM === $type) {
            [$horizontal, $leftChar, $midChar, $rightChar] = [$borders[0], $crossings[9], $crossings[10], $crossings[11]];
        } else {
            [$horizontal, $leftChar, $midChar, $rightChar] = [$borders[0], $crossings[7], $crossings[6], $crossings[5]];
        }

        // only draw a crossing where a vertical border meets the separator; a cell
        // spanning several columns has no border on the columns it covers
        $hasLineAbove = self::SEPARATOR_TOP !== $type;
        $hasLineBelow = self::SEPARATOR_BOTTOM !== $type;
        $columnsAbove = null !== $rowAbove ? $this->getRowColumns($rowAbove) : null;
        $columnsBelow = null !== $rowBelow ? $this->getRowColumns($rowBelow) : null;

        $markup = $leftChar;
        for ($column = 0; $column < $count; ++$column) {
            $markup .= str_repeat($horizontal, $this->effectiveColumnWidths[$column]);
            if ($column === $count - 1) {
                $markup .= $rightChar;

                continue;
            }

            $borderAbove = $hasLineAbove && (null === $columnsAbove || \in_array($column + 1, $columnsAbove, true));
            $borderBelow = $hasLineBelow && (null === $columnsBelow || \in_array($column + 1, $columnsBelow, true));
            // the one-sided junctions reuse the top/bottom crossing chars; for the "box-double"
            // style these are double-horizontal (╤/╧) while an inner separator is single (─), as
            // that style has no single-line ┬/┴ to fall back to
            $markup .= match (true) {
                $borderAbove && $borderBelow => $midChar,
                $borderBelow => $crossings[2],
                $borderAbove => $crossings[6],
                default => $horizontal,
            };
        }

        if (null !== $title) {
            $title = $this->closeStyles($title);
            $titleLength = Helper::width(Helper::removeDecoration($formatter = $this->output->getFormatter(), $formattedTitle = \sprintf($titleFormat, $title)));
            $markupLength = Helper::width($markup);
            if ($titleLength > $limit = $markupLength - 4) {
                $formatLength = Helper::width(Helper::removeDecoration($formatter, \sprintf($titleFormat, '')));
                // cutting the title in the middle of its tags would break them, or leave their style open
                $title = Helper::substrToWidth(Helper::removeDecoration($formatter, $title), $limit - $formatLength - 3).'...';
                $formattedTitle = \sprintf($titleFormat, OutputFormatter::escape($title));
                $titleLength = Helper::width(Helper::removeDecoration($formatter, $formattedTitle));
            }

            $titleStart = intdiv($markupLength - $titleLength, 2);
            if (false === mb_detect_encoding($markup, null, true)) {
                $markup = substr_replace($markup, $formattedTitle, $titleStart, $titleLength);
            } else {
                $markup = mb_substr($markup, 0, $titleStart).$formattedTitle.mb_substr($markup, $titleStart + $titleLength);
            }
        }

        return \sprintf($this->style->getBorderFormat(), $markup);
    }

    /**
     * Renders vertical column separator.
     */
    private function renderColumnSeparator(int $type = self::BORDER_OUTSIDE): string
    {
        $borders = $this->style->getBorderChars();

        return \sprintf($this->style->getBorderFormat(), self::BORDER_OUTSIDE === $type ? $borders[1] : $borders[3]);
    }

    /**
     * Renders table row.
     *
     * Example:
     *
     *     | 9971-5-0210-0 | A Tale of Two Cities  | Charles Dickens  |
     */
    private function renderRow(array $row, string $cellFormat, ?string $firstCellFormat = null): string
    {
        $rowContent = $this->renderColumnSeparator(self::BORDER_OUTSIDE);
        $columns = $this->getRowColumns($row);
        $last = array_key_last($columns);
        foreach ($columns as $i => $column) {
            if ($firstCellFormat && 0 === $i) {
                $rowContent .= $this->renderCell($row, $column, $firstCellFormat);
            } else {
                $rowContent .= $this->renderCell($row, $column, $cellFormat);
            }
            $rowContent .= $this->renderColumnSeparator($last === $i ? self::BORDER_OUTSIDE : self::BORDER_INSIDE);
        }

        return $rowContent;
    }

    /**
     * Renders table cell with padding.
     */
    private function renderCell(array $row, int $column, string $cellFormat): string
    {
        $cell = $row[$column] ?? '';
        $width = $this->effectiveColumnWidths[$column];
        if ($cell instanceof TableCell && $cell->getColspan() > 1) {
            // add the width of the following columns(numbers of colspan).
            foreach (range($column + 1, $column + $cell->getColspan() - 1) as $nextColumn) {
                $width += $this->getColumnSeparatorWidth() + $this->effectiveColumnWidths[$nextColumn];
            }
        }

        $style = $this->getColumnStyle($column);

        if ($cell instanceof TableSeparator) {
            return \sprintf($style->getBorderFormat(), str_repeat($style->getBorderChars()[2], $width));
        }

        $content = \sprintf($style->getCellRowContentFormat(), OutputFormatter::escapeTrailingBackslash($cell));
        // str_pad won't work properly with multi-byte strings, we need to fix the padding
        $width += \strlen($content) - Helper::width(Helper::removeDecoration($this->output->getFormatter(), $content));

        $padType = $style->getPadType();
        if ($cell instanceof TableCell && $cell->getStyle() instanceof TableCellStyle) {
            // the lines of a cell split into several rows get the style of the cell, even when a tag wraps them
            $isNotStyledByTag = isset($this->cellLines[$cell]) || !preg_match('/^<(\w+|(\w+=[\w,]+;?)*)>.+<\/(\w+|(\w+=\w+;?)*)?>$/', $cell);
            if ($isNotStyledByTag) {
                $cellFormat = $cell->getStyle()->getCellFormat();
                if (!\is_string($cellFormat)) {
                    $tag = http_build_query($cell->getStyle()->getTagOptions(), '', ';');
                    $cellFormat = '<'.$tag.'>%s</>';
                }
            }

            $padType = $cell->getStyle()->getPadByAlign();
        }

        return \sprintf($cellFormat, OutputFormatter::escapeTrailingBackslash(str_pad($content, $width, $style->getPaddingChar(), $padType)));
    }

    /**
     * Calculate number of columns for this table.
     */
    private function calculateNumberOfColumns(array $rows): void
    {
        $columns = [0];
        foreach ($rows as $row) {
            if ($row instanceof TableSeparator) {
                continue;
            }

            $columns[] = $this->getNumberOfColumns($row);
        }

        $this->numberOfColumns = max($columns);
    }

    private function prepareRows(array $rows, array $hidden): TableRows
    {
        if ($hidden) {
            $columns = array_values(array_diff_key(range(0, $this->numberOfColumns - 1), $hidden));
            foreach (['columnStyles', 'columnWidths', 'configuredColumnWidths', 'columnMaxWidths'] as $property) {
                $values = $this->$property;
                $this->$property = [];
                foreach ($columns as $index => $original) {
                    if (isset($values[$original])) {
                        $this->{$property}[$index] = $values[$original];
                    }
                }
            }
        }

        $groups = $this->buildTableRows($rows, $hidden);
        $this->numberOfColumns -= \count($hidden);
        $this->calculateColumnsWidth($groups);

        return $groups;
    }

    private function buildTableRows(array $rows, array $hidden): TableRows
    {
        /** @var WrappableOutputFormatterInterface $formatter */
        $formatter = $this->output->getFormatter();
        $isMarkdown = self::$styles['markdown'] === $this->style;
        $lengthColumnBorder = $this->getColumnSeparatorWidth() + $this->getContentFormatWidth($this->style);
        $unmergedRows = [];
        for ($rowKey = 0; $rowKey < \count($rows); ++$rowKey) {
            $rows = $this->fillNextRows($rows, $rowKey);
            if ($hidden && $rows[$rowKey] && !$rows[$rowKey] instanceof TableSeparator) {
                $rows[$rowKey] = $this->filterColumns($rows[$rowKey], $hidden);
            }

            // Remove any new line breaks and replace it with a new line
            $firstColumn = $colspan = 0;
            foreach ($rows[$rowKey] as $column => $cell) {
                $firstColumn += $colspan;
                $colspan = $cell instanceof TableCell ? $cell->getColspan() : 1;

                $minWrappedWidth = 0;
                $widthApplied = [];
                for ($i = $firstColumn; $i < ($firstColumn + $colspan); ++$i) {
                    if (isset($this->columnMaxWidths[$i])) {
                        $minWrappedWidth += $this->columnMaxWidths[$i];
                        $widthApplied[] = ['type' => 'max', 'column' => $i];
                    } elseif (($this->columnWidths[$i] ?? 0) > 0 && $colspan > 1) {
                        $minWrappedWidth += $this->columnWidths[$i];
                        $widthApplied[] = ['type' => 'min', 'column' => $i];
                    }
                }
                if (!\in_array('max', array_column($widthApplied, 'type'), true)) {
                    // the columns can grow to fit the cell
                    $minWrappedWidth = 0;
                } elseif (1 === \count($widthApplied)) {
                    if ($colspan > 1) {
                        $minWrappedWidth *= $colspan;  // previous logic
                    }
                } elseif (\count($widthApplied) > 1) {
                    $minWrappedWidth += (\count($widthApplied) - 1) * $lengthColumnBorder;
                }

                $cellStyle = $cell instanceof TableCell ? $cell->getStyle() : null;
                $cellWidth = Helper::width(Helper::removeDecoration($formatter, $cell));
                if ($wrapped = $minWrappedWidth && $cellWidth > $minWrappedWidth) {
                    // the wrapped cell is already formatted and gets formatted again when rendered
                    $cell = str_replace(['<', '>'], ['\\<', '\\>'], $formatter->formatAndWrap($cell, $minWrappedWidth));
                }
                // update minimal columnWidths for spanned columns
                if ($colspan > 1 && $minWrappedWidth > 0) {
                    $columnsMinWidthProcessed = [];
                    $cellWidth = min($cellWidth, $minWrappedWidth);
                    foreach ($widthApplied as $item) {
                        if ('max' === $item['type'] && $cellWidth >= $this->columnMaxWidths[$item['column']]) {
                            $minWidthColumn = $this->columnMaxWidths[$item['column']];
                            $this->columnWidths[$item['column']] = $minWidthColumn;
                            $columnsMinWidthProcessed[$item['column']] = true;
                            $cellWidth -= $minWidthColumn + $lengthColumnBorder;
                        } elseif ('min' === $item['type'] && ($this->configuredColumnWidths[$item['column']] ?? 0) > 0) {
                            // this column already covers part of the cell, so share only the rest
                            $columnsMinWidthProcessed[$item['column']] = true;
                            $cellWidth -= $this->configuredColumnWidths[$item['column']] + $lengthColumnBorder;
                        }
                    }
                    for ($i = $firstColumn; $i < ($firstColumn + $colspan); ++$i) {
                        if (isset($columnsMinWidthProcessed[$i])) {
                            continue;
                        }
                        // a width set through setColumnWidth() is a minimum, unlike one computed for an earlier row
                        $this->columnWidths[$i] = max($this->configuredColumnWidths[$i] ?? 0, $cellWidth + $lengthColumnBorder);
                    }
                }
                if ($isMarkdown && !$cell instanceof TableSeparator) {
                    // double the backslashes before a <br> so that markdown does not escape it, and add one that the output formatter removes
                    $escaped = preg_replace(['/\\\\++(?=[\r\n])/', '/\r\n?|\n/'], ['$0$0\\\\', '<br>'], str_replace('|', '\|', $cell ?? ''));
                    $rows[$rowKey][$column] = $cell instanceof TableCell || $colspan > 1 || null !== $cellStyle ? new TableCell($escaped, ['colspan' => $colspan, 'style' => $cellStyle]) : $escaped;

                    continue;
                }
                if (!$wrapped && !str_contains($cell ?? '', "\n")) {
                    continue;
                }
                $escaped = implode("\n", \array_map(OutputFormatter::escapeTrailingBackslash(...), preg_split('/\r?\n/', $wrapped ? $cell : $this->closeStyles(str_replace("\r\n", "\n", $cell), "\n"))));
                $lines = explode("\n", str_replace("\n", '<fg=default;bg=default></>'."\n", $escaped));
                foreach ($lines as $lineKey => $line) {
                    if ($colspan > 1 || null !== $cellStyle) {
                        $line = new TableCell($line, ['colspan' => $colspan, 'style' => $cellStyle]);
                        $this->cellLines[$line] = true;
                    }
                    if (0 === $lineKey) {
                        $rows[$rowKey][$column] = $line;
                    } else {
                        if (!\array_key_exists($rowKey, $unmergedRows) || !\array_key_exists($lineKey, $unmergedRows[$rowKey])) {
                            $unmergedRows[$rowKey][$lineKey] = $this->copyRow($rows, $rowKey);
                        }
                        $unmergedRows[$rowKey][$lineKey][$column] = $line;
                    }
                }
            }
        }

        return new TableRows(function () use ($rows, $unmergedRows): \Traversable {
            foreach ($rows as $rowKey => $row) {
                $rowGroup = [$row instanceof TableSeparator ? $row : $this->fillCells($row)];

                if (isset($unmergedRows[$rowKey])) {
                    foreach ($unmergedRows[$rowKey] as $row) {
                        $rowGroup[] = $row instanceof TableSeparator ? $row : $this->fillCells($row);
                    }
                }
                yield $rowGroup;
            }
        });
    }

    /**
     * fill rows that contains rowspan > 1.
     *
     * @throws InvalidArgumentException
     */
    private function fillNextRows(array $rows, int $line): array
    {
        $this->cellLines ??= new \WeakMap();
        $unmergedRows = [];
        $column = 0;
        foreach ($rows[$line] as $cellKey => $cell) {
            if (null !== $cell && !$cell instanceof TableCell && !\is_scalar($cell) && !$cell instanceof \Stringable) {
                throw new InvalidArgumentException(\sprintf('A cell must be a TableCell, a scalar or an object implementing "__toString()", "%s" given.', get_debug_type($cell)));
            }
            if ($cell instanceof TableCell && $cell->getRowspan() > 1) {
                $nbLines = $cell->getRowspan() - 1;
                $value = '';
                if (str_contains($cell, "\n")) {
                    $eol = str_contains($cell, "\r\n") ? "\r\n" : "\n";
                    $lines = $this->splitCellLines($cell);

                    $rows[$line][$cellKey] = new TableCell($lines[0], ['colspan' => $cell->getColspan(), 'style' => $cell->getStyle()]);
                    $this->cellLines[$rows[$line][$cellKey]] = true;
                    unset($lines[0]);
                    $nbLines = max($nbLines, \count($lines));
                    $value = implode($eol, $lines);
                }

                // only fill the next row, the rows below are filled from that row after its own cells that span rows
                $unmergedRows[$line + 1][$column] = new TableCell($value, ['rowspan' => $nbLines, 'colspan' => $cell->getColspan(), 'style' => $cell->getStyle()]);
                $this->cellLines[$unmergedRows[$line + 1][$column]] = true;
            }

            $column += $cell instanceof TableCell ? $cell->getColspan() : 1;
        }

        foreach ($unmergedRows as $unmergedRowKey => $unmergedRow) {
            // we need to know if $unmergedRow will be merged or inserted into $rows
            if (isset($rows[$unmergedRowKey]) && \is_array($rows[$unmergedRowKey]) && ($this->getNumberOfColumns($rows[$unmergedRowKey]) + $this->getNumberOfColumns($unmergedRow) <= $this->numberOfColumns)) {
                foreach ($unmergedRow as $column => $cell) {
                    // insert cell into row at column position
                    array_splice($rows[$unmergedRowKey], $this->getCellPosition($rows[$unmergedRowKey], $column), 0, [$cell]);
                }
            } else {
                $row = $this->copyRow($rows, $unmergedRowKey - 1);
                foreach ($unmergedRow as $column => $cell) {
                    array_splice($row, $this->getCellPosition($row, $column), 1, [$cell]);
                }
                array_splice($rows, $unmergedRowKey, 0, [$row]);
            }
        }

        return $rows;
    }

    /**
     * fill cells for a row that contains colspan > 1.
     */
    private function fillCells(iterable $row): iterable
    {
        $newRow = [];

        foreach ($row as $column => $cell) {
            $newRow[] = $cell;
            if ($cell instanceof TableCell && $cell->getColspan() > 1) {
                if (self::$styles['markdown'] === $this->style) {
                    // markdown has no colspan and needs one cell per column, so the cell only fills the first column it spans
                    $newRow[array_key_last($newRow)] = new TableCell((string) $cell, ['style' => $cell->getStyle()]);
                }
                foreach (range($column + 1, $column + $cell->getColspan() - 1) as $position) {
                    // insert empty value at column position
                    $newRow[] = '';
                }
            }
        }

        return $newRow ?: $row;
    }

    private function copyRow(array $rows, int $line): array
    {
        $row = $rows[$line];
        foreach ($row as $cellKey => $cellValue) {
            $row[$cellKey] = '';
            if ($cellValue instanceof TableCell) {
                $row[$cellKey] = new TableCell('', ['colspan' => $cellValue->getColspan()]);
            }
        }

        return $row;
    }

    private function splitCellLines(string $cell): array
    {
        return explode("\n", $this->closeStyles(str_replace("\r\n", "\n", $cell), "\n"));
    }

    /**
     * Closes the styles that a cell or a title leaves open at its end.
     *
     * With $eol, closes the styles that span a line break at the end of each line, and reopens them on the next line.
     */
    private function closeStyles(mixed $cell, ?string $eol = null): mixed
    {
        if (!\is_string($cell) && !$cell instanceof \Stringable || !str_contains($value = (string) $cell, '<') || null !== $eol && !str_contains($value, $eol) || !($formatter = $this->output->getFormatter()) instanceof OutputFormatter) {
            return $cell;
        }

        $lines = null === $eol ? [$value] : explode($eol, $value);
        // the tags that are open at the start of each line, then at the end of the last one, with the codes of their style and their closing tag
        $openTags = [[]];
        foreach ($lines as $i => $line) {
            $tags = $openTags[$i];
            preg_match_all('#(?<!\\\\)<(?:[a-z](?:[^\\\\<>]++|\\\\.)*+|/(?:[a-z][^<>]*+)?)>#i', $line, $matches);

            foreach ($matches[0] as $tag) {
                if ('</>' !== $tag) {
                    // the formatter pushes the style of a style tag, and prints any other tag as is
                    $name = ltrim(substr($tag, 1), '/');
                    $this->tagStyles[$name] ??= '' === $formatter->format('<'.$name) ? $formatter->getStyleStack()->pop()->apply('') : false;
                    if (false === $style = $this->tagStyles[$name]) {
                        continue;
                    }

                    if ('/' !== $tag[1]) {
                        // a closing tag cannot contain an escaped "<" or ">"
                        $tags[] = [$tag, $style, strpbrk(substr($tag, 1, -1), '<>') ? '</>' : '</'.substr($tag, 1)];
                        continue;
                    }
                }

                if (!$tags) {
                    continue;
                } elseif ('</>' === $tag) {
                    array_pop($tags);
                } else {
                    // like the formatter, close the last tag that has the same style, and the ones opened after it
                    for ($j = \count($tags) - 1; $j >= 0; --$j) {
                        if ($style === $tags[$j][1]) {
                            array_splice($tags, $j);
                            break;
                        }
                    }
                }
            }

            $openTags[] = $tags;
        }

        if (!array_filter(\array_slice($openTags, 1, null === $eol ? null : -1))) {
            return $cell;
        }

        foreach ($lines as $i => $line) {
            // closing tags go before the trailing backslashes of the line, which would escape them otherwise
            $text = rtrim($line, '\\');
            $line = $text.implode('', array_reverse(array_column($openTags[$i + 1], 2))).substr($line, \strlen($text));
            $lines[$i] = implode('', array_column($openTags[$i], 0)).$line;
        }
        $value = implode($eol ?? '', $lines);

        return $cell instanceof TableCell ? new TableCell($value, ['rowspan' => $cell->getRowspan(), 'colspan' => $cell->getColspan(), 'style' => $cell->getStyle()]) : $value;
    }

    /**
     * Gets number of columns by row.
     */
    private function getNumberOfColumns(array $row): int
    {
        $columns = \count($row);
        foreach ($row as $column) {
            $columns += $column instanceof TableCell ? ($column->getColspan() - 1) : 0;
        }

        return $columns;
    }

    /**
     * Gets the position in the given row of the cell that starts at the given column.
     */
    private function getCellPosition(array $row, int $column): int
    {
        $position = 0;
        foreach ($row as $cell) {
            if ($column <= 0) {
                break;
            }
            $column -= $cell instanceof TableCell ? $cell->getColspan() : 1;
            ++$position;
        }

        return $position;
    }

    /**
     * Gets list of columns for the given row.
     */
    private function getRowColumns(array $row): array
    {
        $columns = range(0, $this->numberOfColumns - 1);
        foreach ($row as $cellKey => $cell) {
            if ($cell instanceof TableCell && $cell->getColspan() > 1) {
                // exclude grouped columns.
                $columns = array_diff($columns, range($cellKey + 1, $cellKey + $cell->getColspan() - 1));
            }
        }

        return $columns;
    }

    /**
     * Calculates columns widths.
     */
    private function calculateColumnsWidth(iterable $groups): void
    {
        $formatter = $this->output->getFormatter();

        // Initialize max widths for all columns
        $maxColumnWidths = array_fill(0, $this->numberOfColumns, 0);

        // Single pass through all rows to calculate all column widths at once
        foreach ($groups as $group) {
            foreach ($group as $row) {
                if ($row instanceof TableSeparator) {
                    continue;
                }

                // Process TableCell colspan splitting once per row
                foreach ($row as $i => $cell) {
                    if ($cell instanceof TableCell && $cell->getColspan() > 1) {
                        $textLength = Helper::width(Helper::removeDecoration($formatter, $cell));
                        if ($textLength > 0) {
                            // split the width, not the text: a grapheme can have several characters, and a character can take several columns
                            $contentColumns = str_split(str_repeat(' ', $textLength), (int) ceil($textLength / $cell->getColspan()));
                            foreach ($contentColumns as $position => $content) {
                                $row[$i + $position] = $content;
                            }
                        }
                    }
                }

                // Calculate width for each column in this row
                for ($column = 0; $column < $this->numberOfColumns; ++$column) {
                    $cellWidth = $this->getCellWidth($row, $column, $formatter);
                    if ($cellWidth > $maxColumnWidths[$column]) {
                        $maxColumnWidths[$column] = $cellWidth;
                    }
                }
            }
        }

        for ($column = 0; $column < $this->numberOfColumns; ++$column) {
            $this->effectiveColumnWidths[$column] = $maxColumnWidths[$column] + $this->getContentFormatWidth($this->getColumnStyle($column));
        }
    }

    private function getColumnSeparatorWidth(): int
    {
        return Helper::width(Helper::removeDecoration($this->output->getFormatter(), $this->renderColumnSeparator(self::BORDER_INSIDE)));
    }

    /**
     * Gets the number of columns that the cell content format adds around the content.
     */
    private function getContentFormatWidth(TableStyle $style): int
    {
        return Helper::width(Helper::removeDecoration($this->output->getFormatter(), \sprintf($style->getCellRowContentFormat(), '')));
    }

    private function getCellWidth(array $row, int $column, OutputFormatterInterface $formatter): int
    {
        $cellWidth = 0;

        if (isset($row[$column])) {
            $cell = $row[$column];
            $cellWidth = Helper::width(Helper::removeDecoration($formatter, $cell));
        }

        $columnWidth = $this->columnWidths[$column] ?? 0;
        $cellWidth = max($cellWidth, $columnWidth);

        return isset($this->columnMaxWidths[$column]) && self::$styles['markdown'] !== $this->style ? min($this->columnMaxWidths[$column], $cellWidth) : $cellWidth;
    }

    /**
     * Called after rendering to cleanup cache data.
     */
    private function cleanup(): void
    {
        $this->effectiveColumnWidths = [];
        $this->tagStyles = [];
        $this->cellLines = null;
        unset($this->numberOfColumns);
    }

    private function filterColumns(array $row, array $hidden): array
    {
        $visible = [];
        $column = 0;
        foreach ($row as $cell) {
            $span = $cell instanceof TableCell ? $cell->getColspan() : 1;
            $remaining = 0;
            for ($i = 0; $i < $span; ++$i) {
                if (!isset($hidden[$column++])) {
                    ++$remaining;
                }
            }
            if (!$remaining) {
                continue;
            }

            if ($cell instanceof TableCell && $remaining !== $span) {
                $options = ['colspan' => $remaining, 'rowspan' => $cell->getRowspan(), 'style' => $cell->getStyle()];
                $replacement = $cell instanceof TableSeparator ? new TableSeparator($options) : new TableCell((string) $cell, $options);
                if (isset($this->cellLines[$cell])) {
                    $this->cellLines[$replacement] = true;
                }
                $cell = $replacement;
            }
            $visible[] = $cell;
        }

        return $visible ?: [''];
    }

    /**
     * @return array<string, TableStyle>
     */
    private static function initStyles(): array
    {
        $markdown = new TableStyle();
        $markdown
            ->setDefaultCrossingChar('|')
            ->setDisplayOutsideBorder(false)
        ;

        $borderless = new TableStyle();
        $borderless
            ->setHorizontalBorderChars('=')
            ->setVerticalBorderChars(' ')
            ->setDefaultCrossingChar(' ')
        ;

        $compact = new TableStyle();
        $compact
            ->setHorizontalBorderChars('')
            ->setVerticalBorderChars('')
            ->setDefaultCrossingChar('')
            ->setCellRowContentFormat('%s ')
        ;

        $styleGuide = new TableStyle();
        $styleGuide
            ->setHorizontalBorderChars('-')
            ->setVerticalBorderChars(' ')
            ->setDefaultCrossingChar(' ')
            ->setCellHeaderFormat('%s')
        ;

        $box = (new TableStyle())
            ->setHorizontalBorderChars('─')
            ->setVerticalBorderChars('│')
            ->setCrossingChars('┼', '┌', '┬', '┐', '┤', '┘', '┴', '└', '├')
        ;

        $boxDouble = (new TableStyle())
            ->setHorizontalBorderChars('═', '─')
            ->setVerticalBorderChars('║', '│')
            ->setCrossingChars('┼', '╔', '╤', '╗', '╢', '╝', '╧', '╚', '╟', '╠', '╪', '╣')
        ;

        return [
            'default' => new TableStyle(),
            'markdown' => $markdown,
            'borderless' => $borderless,
            'compact' => $compact,
            'symfony-style-guide' => $styleGuide,
            'box' => $box,
            'box-double' => $boxDouble,
        ];
    }

    private function resolveStyle(TableStyle|string $name): TableStyle
    {
        if ($name instanceof TableStyle) {
            return $name;
        }

        return self::$styles[$name] ?? throw new InvalidArgumentException(\sprintf('Style "%s" is not defined.', $name));
    }

    /**
     * @return string[]
     */
    private function renderLines(): array
    {
        $output = $this->output;
        $buffer = new BufferedOutput($output->getVerbosity(), true, $output->getFormatter());
        $maxWidth = $this->maxWidth;
        $this->maxWidth = $this->getMaxWidth();
        $this->output = $buffer;

        try {
            $this->render();
        } finally {
            $this->output = $output;
            $this->maxWidth = $maxWidth;
        }

        return preg_split('/(?<=\n)/', $buffer->fetch(), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
