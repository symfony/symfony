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

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Code;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\Extension\Strikethrough\Strikethrough;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Extension\Table\TableCell;
use League\CommonMark\Extension\Table\TableRow;
use League\CommonMark\Extension\Table\TableSection;
use League\CommonMark\Extension\TaskList\TaskListItemMarker;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerHelper;
use League\CommonMark\Parser\MarkdownParser;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\TextWrapper;
use Symfony\Component\Tui\Exception\LogicException;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\Markdown\DarkTerminalTheme;
use Symfony\Component\Tui\Widget\Util\StringUtils;
use Tempest\Highlight\Highlighter;

/**
 * Renders markdown text with styling using league/commonmark and tempest/highlight.
 *
 * Supports headings, bold, italic, code, lists, links, blockquotes, tables, and horizontal rules.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class MarkdownWidget extends AbstractWidget
{
    /** A longer word, like a URL, is cut rather than taking the width of the other columns of a table. */
    private const int MAX_UNBROKEN_WORD_WIDTH = 30;

    private MarkdownParser $parser;
    private Highlighter $highlighter;

    /**
     * ANSI codes to restore the context's style after inline style overrides.
     *
     * When the Markdown widget is rendered inside a styled context (e.g. gray italic
     * for thinking blocks), inline styles (yellow for code, bold for strong, etc.)
     * emit reset codes that cancel the context's attributes. This restore sequence
     * re-applies the context's formatting after each inline style.
     */
    private string $restoreContext = '';

    /**
     * ANSI codes to restore the style of the block being rendered (a heading, a blockquote) after inline style overrides, which reset it otherwise.
     */
    private string $restoreBlock = '';

    public function __construct(
        private string $text = '',
        ?MarkdownParser $parser = null,
        ?Highlighter $highlighter = null,
    ) {
        if (!class_exists(MarkdownParser::class)) {
            throw new LogicException(\sprintf('You cannot use "%s" as the CommonMark package is not installed. Try running "composer require league/commonmark".', __CLASS__));
        }

        $this->text = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($text));
        if (null === $parser) {
            $environment = new Environment();
            $environment->addExtension(new CommonMarkCoreExtension());
            $environment->addExtension(new GithubFlavoredMarkdownExtension());
            $parser = new MarkdownParser($environment);
        }
        $this->parser = $parser;

        if (null === $highlighter && !class_exists(Highlighter::class)) {
            throw new LogicException(\sprintf('You cannot use "%s" as the Tempest Highlight package is not installed. Try running "composer require tempest/highlight".', __CLASS__));
        }
        $this->highlighter = $highlighter ?? new Highlighter(new DarkTerminalTheme());
    }

    /**
     * @return $this
     */
    public function setText(string $text): static
    {
        $text = StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($text));

        if ($this->text !== $text) {
            $this->text = $text;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * Get the markdown text.
     */
    public function getText(): string
    {
        return $this->text;
    }

    /**
     * @return string[]
     */
    public function render(RenderContext $context): array
    {
        if ('' === trim($this->text)) {
            return [];
        }

        return $this->renderMarkdown($context);
    }

    /**
     * @return string[]
     */
    private function renderMarkdown(RenderContext $context): array
    {
        // Context already has inner dimensions (chrome subtracted by the Renderer)
        $contentColumns = $context->getColumns();

        // Compute the restore sequence from the context's resolved style.
        // When the context has styling (e.g. gray italic for thinking blocks),
        // inline styles (yellow for code, bold for strong, etc.) emit reset codes
        // that cancel the context's attributes. This restore sequence re-applies them.
        $this->restoreContext = $context->getStyle()->getAnsiRestore();

        // Parse markdown to AST
        $document = $this->parser->parse($this->text);
        self::trimPartialClosingFence($document, $this->text);
        self::removeHtmlComments($document, $this->text);

        // Render AST to styled lines
        $renderedLines = $this->renderDocument($document, $contentColumns);

        // Wrap all lines to ensure they fit within width
        $wrappedLines = [];
        foreach ($renderedLines as $line) {
            array_push($wrappedLines, ...TextWrapper::wrapTextWithAnsi($line, $contentColumns));
        }

        return $wrappedLines;
    }

    /**
     * @return string[]
     */
    private function renderDocument(Document $document, int $columns): array
    {
        $lines = [];
        $isFirst = true;

        foreach ($document->children() as $child) {
            // Add spacing between blocks
            if (!$isFirst && !$child instanceof TableRow) {
                $lines[] = '';
            }
            $isFirst = false;

            $blockLines = $this->renderNode($child, $columns);
            array_push($lines, ...$blockLines);
        }

        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderNode(Node $node, int $columns): array
    {
        return match (true) {
            $node instanceof Heading => $this->renderHeading($node, $columns),
            $node instanceof Paragraph => $this->renderParagraph($node, $columns),
            $node instanceof FencedCode => $this->renderFencedCode($node, $columns),
            $node instanceof IndentedCode => $this->renderIndentedCode($node, $columns),
            $node instanceof BlockQuote => $this->renderBlockQuote($node, $columns),
            $node instanceof ListBlock => $this->renderList($node, $columns),
            $node instanceof ThematicBreak => [$this->resolveElement('hr')->apply(str_repeat('─', $columns))],
            $node instanceof Table => $this->renderTable($node, $columns),
            $node instanceof HtmlBlock => TextWrapper::wrapTextWithAnsi($this->resolveElement('code')->apply($node->getLiteral()).$this->restoreContext, $columns),
            default => $this->renderGenericBlock($node, $columns),
        };
    }

    /**
     * @return string[]
     */
    private function renderHeading(Heading $heading, int $columns): array
    {
        $headingStyle = $this->resolveElement('heading');

        $previousRestoreBlock = $this->restoreBlock;
        $this->restoreBlock .= $headingStyle->getAnsiRestore();
        try {
            $text = $this->renderInlineNodes($heading);
        } finally {
            $this->restoreBlock = $previousRestoreBlock;
        }

        $styledText = $headingStyle->apply($text);

        return TextWrapper::wrapTextWithAnsi($styledText, $columns);
    }

    /**
     * @return string[]
     */
    private function renderParagraph(Paragraph $paragraph, int $columns): array
    {
        $text = $this->renderInlineNodes($paragraph);

        return TextWrapper::wrapTextWithAnsi($text, $columns);
    }

    /**
     * @return string[]
     */
    private function renderFencedCode(FencedCode $code, int $columns): array
    {
        $language = $code->getInfoWords()[0] ?? null;
        $content = rtrim($code->getLiteral(), "\n");

        return $this->renderCodeBlock($content, $language, $columns);
    }

    /**
     * @return string[]
     */
    private function renderIndentedCode(IndentedCode $code, int $columns): array
    {
        $content = rtrim($code->getLiteral(), "\n");

        return $this->renderCodeBlock($content, null, $columns);
    }

    /**
     * @return string[]
     */
    private function renderCodeBlock(string $code, ?string $language, int $columns): array
    {
        $lines = [];

        $codeBlockBorderStyle = $this->resolveElement('code-block-border');

        // Top border
        $lines[] = $codeBlockBorderStyle->apply(str_repeat('─', $columns));

        $indent = '  '; // Code block indent
        $availableColumns = max(1, $columns - \strlen($indent));

        // Try syntax highlighting with tempest/highlight
        $highlighted = null;
        if (null !== $language && '' !== $language) {
            try {
                $highlighted = $this->highlighter->parse($code, $language);
            } catch (\Throwable) {
                // Fall back to plain text
            }
        }

        foreach (TextWrapper::wrapTextWithAnsi($highlighted ?? $code, $availableColumns) as $line) {
            $lines[] = $indent.AnsiUtils::truncateToWidth($line, $availableColumns, '', true);
        }

        // Bottom border
        $lines[] = $codeBlockBorderStyle->apply(str_repeat('─', $columns));

        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderBlockQuote(BlockQuote $quote, int $columns): array
    {
        $lines = [];
        $quoteColumns = max(1, $columns - 2);
        $quoteStyle = $this->resolveElement('quote');
        $quoteBorderStyle = $this->resolveElement('quote-border');

        foreach ($quote->children() as $child) {
            $previousRestoreBlock = $this->restoreBlock;
            $this->restoreBlock .= $quoteStyle->getAnsiRestore();
            try {
                $childLines = $this->renderNode($child, $quoteColumns);
            } finally {
                $this->restoreBlock = $previousRestoreBlock;
            }
            foreach ($childLines as $line) {
                $styledLine = $quoteStyle->apply($line);
                $border = $quoteBorderStyle->apply('│ ').$this->restoreContext;
                $lines[] = $border.$styledLine;
            }
        }

        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderList(ListBlock $list, int $columns): array
    {
        $lines = [];
        $isOrdered = 'ordered' === $list->getListData()->type;
        $index = $list->getListData()->start ?? 1;
        $listBulletStyle = $this->resolveElement('list-bullet');

        foreach ($list->children() as $item) {
            if (!$item instanceof ListItem) {
                continue;
            }

            // The marker is not always two columns wide: an ordered list
            // reaching 10 needs four, and the content has to be wrapped and
            // indented to whatever this item's marker actually takes.
            $marker = $isOrdered ? $index.'. ' : '• ';
            if (null !== $taskMarker = $this->detachTaskListItemMarker($item)) {
                $marker .= $taskMarker->isChecked() ? '[x] ' : '[ ] ';
            }
            $markerWidth = AnsiUtils::visibleWidth($marker);
            $bullet = $listBulletStyle->apply($marker).$this->restoreContext;
            $continuation = str_repeat(' ', $markerWidth);

            if ($lines && !$list->isTight()) {
                $lines[] = '';
            }

            $content = $this->renderListItemContent($item, max(1, $columns - $markerWidth), $list->isTight()) ?: [''];
            foreach ($content as $i => $line) {
                $lines[] = (0 === $i ? $bullet : $continuation).$line;
            }

            ++$index;
        }

        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderListItemContent(ListItem $item, int $columns, bool $isTight): array
    {
        $parts = [];

        foreach ($item->children() as $child) {
            if ($parts && !$isTight) {
                $parts[] = '';
            }

            if ($child instanceof Paragraph) {
                $text = $this->renderInlineNodes($child);
                $childLines = TextWrapper::wrapTextWithAnsi($text, $columns);
            } else {
                $childLines = $this->renderNode($child, $columns);
            }
            array_push($parts, ...$childLines);
        }

        return $parts;
    }

    /**
     * @return string[]
     */
    private function renderTable(Table $table, int $columns): array
    {
        $headers = [];
        $rows = [];

        foreach ($table->children() as $section) {
            if (!$section instanceof TableSection) {
                continue;
            }

            foreach ($section->children() as $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }

                $cells = [];
                foreach ($row->children() as $cell) {
                    if ($cell instanceof TableCell) {
                        $cells[] = $this->renderInlineNodes($cell);
                    }
                }

                if ($section->isHead()) {
                    $headers = $cells;
                } else {
                    $rows[] = $cells;
                }
            }
        }

        if (!$headers && !$rows) {
            return [];
        }

        return $this->formatTable($headers, $rows, $columns);
    }

    /**
     * @param string[]        $headers
     * @param array<string[]> $rows
     *
     * @return string[]
     */
    private function formatTable(array $headers, array $rows, int $availableColumns): array
    {
        $columnCounts = array_map('count', $rows);
        $columnCounts[] = \count($headers);

        if (0 === $numCols = max($columnCounts)) {
            return [];
        }

        $availableForCells = $availableColumns - (3 * $numCols + 1);

        // What each column needs to show its content unwrapped
        $naturalWidths = $wordWidths = $minWidths = array_fill(0, $numCols, 1);
        foreach ([$headers, ...$rows] as $row) {
            foreach ($row as $i => $cell) {
                $naturalWidths[$i] = max($naturalWidths[$i], AnsiUtils::visibleWidth($cell));
            }
        }

        // When it does not fit, what each column needs without cutting a word, and without losing a wide character
        if (array_sum($naturalWidths) > $availableForCells) {
            foreach ([$headers, ...$rows] as $row) {
                foreach ($row as $i => $cell) {
                    [$wordWidth, $characterWidth] = self::measureWords($cell);
                    $wordWidths[$i] = max($wordWidths[$i], min($wordWidth, self::MAX_UNBROKEN_WORD_WIDTH));
                    $minWidths[$i] = max($minWidths[$i], $characterWidth);
                }
            }
        }

        if ($availableForCells < array_sum($minWidths)) {
            // Fall back to simple text rendering
            $lines = [];
            if ($headers) {
                $lines[] = implode(' | ', $headers);
            }
            foreach ($rows as $row) {
                $lines[] = implode(' | ', $row);
            }

            return $lines;
        }

        $columnWidths = match (true) {
            array_sum($naturalWidths) <= $availableForCells => $naturalWidths,
            array_sum($wordWidths) <= $availableForCells => self::growColumns($wordWidths, $naturalWidths, $availableForCells),
            default => self::shrinkColumns($wordWidths, $minWidths, $availableForCells),
        };

        $lines = [];

        // Top border
        $topBorderCells = array_map(static fn (int $w) => str_repeat('─', $w), $columnWidths);
        $lines[] = '┌─'.implode('─┬─', $topBorderCells).'─┐';

        // Header row
        if ($headers) {
            $headerCellLines = [];
            for ($i = 0; $i < $numCols; ++$i) {
                $text = $headers[$i] ?? '';
                $headerCellLines[] = $this->wrapCellText($text, $columnWidths[$i]);
            }

            $headerLineCount = max(array_map('count', $headerCellLines));

            for ($lineIdx = 0; $lineIdx < $headerLineCount; ++$lineIdx) {
                $rowParts = [];
                for ($colIdx = 0; $colIdx < $numCols; ++$colIdx) {
                    $text = $headerCellLines[$colIdx][$lineIdx] ?? '';
                    $padded = $text.str_repeat(' ', max(0, $columnWidths[$colIdx] - AnsiUtils::visibleWidth($text)));
                    $rowParts[] = $this->resolveElement('bold')->apply($padded);
                }
                $lines[] = '│ '.implode(' │ ', $rowParts).' │';
            }

            // Separator
            $separatorCells = array_map(static fn (int $w) => str_repeat('─', $w), $columnWidths);
            $lines[] = '├─'.implode('─┼─', $separatorCells).'─┤';
        }

        // Data rows
        foreach ($rows as $row) {
            $rowCellLines = [];
            for ($i = 0; $i < $numCols; ++$i) {
                $text = $row[$i] ?? '';
                $rowCellLines[] = $this->wrapCellText($text, $columnWidths[$i]);
            }

            $rowLineCount = max(array_map('count', $rowCellLines));
            for ($lineIdx = 0; $lineIdx < $rowLineCount; ++$lineIdx) {
                $rowParts = [];
                for ($colIdx = 0; $colIdx < $numCols; ++$colIdx) {
                    $text = $rowCellLines[$colIdx][$lineIdx] ?? '';
                    $rowParts[] = $text.str_repeat(' ', max(0, $columnWidths[$colIdx] - AnsiUtils::visibleWidth($text)));
                }
                $lines[] = '│ '.implode(' │ ', $rowParts).' │';
            }
        }

        // Bottom border
        $bottomBorderCells = array_map(static fn (int $w) => str_repeat('─', $w), $columnWidths);
        $lines[] = '└─'.implode('─┴─', $bottomBorderCells).'─┘';

        return $lines;
    }

    /**
     * Share the available width between columns, in proportion to what each one misses to reach its wanted width.
     *
     * @param non-empty-list<int> $widths    The least width of each column, which fit in the available width together
     * @param non-empty-list<int> $wanted    The wanted width of each column, which don't fit together
     * @param int                 $available The width to fill
     *
     * @return non-empty-list<int>
     */
    private static function growColumns(array $widths, array $wanted, int $available): array
    {
        $extra = $available - array_sum($widths);
        $missing = array_sum($wanted) - array_sum($widths);

        foreach ($widths as $i => $width) {
            $widths[$i] += intdiv(($wanted[$i] - $width) * $extra, $missing);
        }

        // Rounding down leaves less than one column of text per table column
        $remaining = $available - array_sum($widths);
        foreach ($widths as $i => $width) {
            if (0 < $remaining && $width < $wanted[$i]) {
                ++$widths[$i];
                --$remaining;
            }
        }

        return $widths;
    }

    /**
     * Share the available width equally between columns whose words don't fit in it together.
     *
     * A column that needs less than its share leaves the rest to the others, so only the longest words are cut.
     *
     * @param non-empty-list<int> $widths    The width of the longest word of each column
     * @param non-empty-list<int> $minWidths The least width of each column, which fit in the available width together
     * @param int                 $available The width to fill
     *
     * @return non-empty-list<int>
     */
    private static function shrinkColumns(array $widths, array $minWidths, int $available): array
    {
        $order = array_keys($widths);
        usort($order, static fn (int $a, int $b): int => $widths[$a] <=> $widths[$b]);

        $left = \count($order);
        foreach ($order as $i) {
            $widths[$i] = max($minWidths[$i], min($widths[$i], intdiv($available, $left--)));
            $available -= $widths[$i];
        }

        return $widths;
    }

    /**
     * @return array{int, int} The width of the longest word, and the width of the widest character
     */
    private static function measureWords(string $text): array
    {
        $text = AnsiUtils::stripAnsiCodes($text);

        if (!preg_match('/[^\x00-\x7F]/', $text)) {
            return [max(array_map(\strlen(...), preg_split('/[ \t\n]+/', $text))), 1];
        }

        // As in TextWrapper, a line can break next to any character of these scripts, and after a soft hyphen or a zero-width space
        $words = preg_split('/[ \t\n]+|(?<=[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}])|(?=[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}])|(?<=[\x{AD}\x{200B}])/u', $text) ?: [$text];

        return [
            max(array_map(AnsiUtils::visibleWidth(...), $words)),
            max(1, ...array_map(AnsiUtils::graphemeWidth(...), grapheme_str_split(str_replace("\t", ' ', $text)) ?: [])),
        ];
    }

    /**
     * @return string[]
     */
    private function wrapCellText(string $text, int $maxWidth): array
    {
        $lines = TextWrapper::wrapTextWithAnsi($text, max(1, $maxWidth));
        $last = \count($lines) - 1;

        // A style that wraps onto the next line of the cell is still open at the end of this one: close it before the padding and the border
        foreach ($lines as $i => $line) {
            if ($i < $last && str_contains($line, "\x1b")) {
                $lines[$i] = $line."\x1b[22;23;24;25;27;28;29;39;49m".$this->restoreContext.$this->restoreBlock;
            }
        }

        return $lines;
    }

    /**
     * @return string[]
     */
    private function renderGenericBlock(Node $node, int $columns): array
    {
        $text = $this->renderInlineNodes($node);
        if ('' === $text) {
            return [];
        }

        return TextWrapper::wrapTextWithAnsi($text, $columns);
    }

    /**
     * Render all inline nodes within a container to a single styled string.
     */
    private function renderInlineNodes(Node $container): string
    {
        $result = '';

        foreach ($container->children() as $child) {
            $result .= $this->renderInlineNode($child);
        }

        return $result;
    }

    private function renderInlineNode(Node $node): string
    {
        $restore = $this->restoreContext.$this->restoreBlock;

        return match (true) {
            // The parser decodes entities like &#27;, after the control bytes of the source were stripped
            $node instanceof Text => StringUtils::stripControlBytes($node->getLiteral()),
            $node instanceof Strong => $this->resolveElement('bold')->apply($this->renderInlineNodes($node)).$restore,
            $node instanceof Emphasis => $this->resolveElement('italic')->apply($this->renderInlineNodes($node)).$restore,
            // A single tilde is too common in text ("5~10") to strike it through
            $node instanceof Strikethrough && '~' === $node->getOpeningDelimiter() => '~'.$this->renderInlineNodes($node).'~',
            $node instanceof Strikethrough => $this->resolveElement('strikethrough')->apply($this->renderInlineNodes($node)).$restore,
            $node instanceof Code => $this->resolveElement('code')->apply($node->getLiteral()).$restore,
            $node instanceof HtmlInline => $this->resolveElement('code')->apply($node->getLiteral()).$restore,
            $node instanceof Link => $this->renderLink($node, $restore),
            $node instanceof Newline => "\n",
            default => $this->renderInlineNodes($node), // For nested structures
        };
    }

    private function renderLink(Link $link, string $restore): string
    {
        $result = $this->resolveElement('link')->apply($this->renderInlineNodes($link)).$restore;

        // The text of an autolink is already its URL, without "mailto:" for an email
        $url = $link->getUrl();
        if (!\in_array(StringContainerHelper::getChildText($link), [$url, preg_replace('/^mailto:/i', '', $url)], true)) {
            $result .= ' '.$this->resolveElement('link-url')->apply('('.$url.')').$restore;
        }

        return self::hyperlink($result, $url);
    }

    /**
     * Make a text open a URL when it is clicked, in the terminals that support it (OSC 8).
     *
     * A terminal only finds the part of a printed URL that is on one row.
     */
    private static function hyperlink(string $text, string $url): string
    {
        // A terminal has no base URL to resolve a fragment or a relative path, and "README.md:12" has no scheme
        if (!preg_match('/^(?:[a-z][a-z\d+.-]+:\/\/|mailto:)./i', $url)) {
            return $text;
        }

        $url = preg_replace_callback('/[^\x21-\x7E]/', static fn (array $match): string => rawurlencode($match[0]), $url);

        // The id tells the terminal that the parts of a link that wraps belong together. It comes from the URL to stay the same in the next render
        return "\x1b]8;id=".hash('crc32b', $url).';'.$url."\x07".$text."\x1b]8;;\x07";
    }

    /**
     * Drop the start of a closing fence from a code block that the text ends in.
     *
     * While the text is streamed, the closing fence arrives one character at a time: until it is complete, it would be shown as a line of code, and the block would shrink once it is.
     */
    private static function trimPartialClosingFence(Document $document, string $text): void
    {
        $node = $document->lastChild();
        while ($node instanceof ListBlock || $node instanceof ListItem || $node instanceof BlockQuote) {
            $node = $node->lastChild();
        }

        if (!$node instanceof FencedCode) {
            return;
        }

        $literal = rtrim($node->getLiteral(), "\n");
        $lastLine = substr($literal, (int) strrpos("\n".$literal, "\n"));

        // The text must end with that line: a closing fence or a line break after it means it is code
        if ('' !== $lastLine && \strlen($lastLine) < $node->getLength() && str_repeat($node->getChar(), \strlen($lastLine)) === $lastLine && \strlen($lastLine) === \strlen($text) - \strlen(rtrim($text, $node->getChar()))) {
            $node->setLiteral(substr($literal, 0, -\strlen($lastLine)));
        }
    }

    /**
     * Remove HTML comments, which are not meant to be shown.
     *
     * A block holding only comments is detached, so it leaves no blank line. Other HTML is kept as text, without its comments.
     */
    private static function removeHtmlComments(Document $document, string $text): void
    {
        if (!str_contains($text, '<!--')) {
            return;
        }

        $nodes = [];
        foreach ($document->iterator() as $node) {
            if (($node instanceof HtmlBlock && HtmlBlock::TYPE_1_CODE_CONTAINER !== $node->getType() && str_contains($node->getLiteral(), '<!--')) || ($node instanceof HtmlInline && str_starts_with($node->getLiteral(), '<!--'))) {
                $nodes[] = $node;
            }
        }

        foreach ($nodes as $node) {
            if ($node instanceof HtmlBlock) {
                // Only a block that starts with a comment runs to its end when the comment is unclosed, as in CommonMark, so a streamed comment stays hidden
                $pattern = HtmlBlock::TYPE_2_COMMENT === $node->getType() ? '/<!--.*?(?:-->|\z)/s' : '/<!--.*?-->/s';
                $html = trim(preg_replace($pattern, '', $node->getLiteral()));
                if ('' !== $html) {
                    $node->setLiteral($html);

                    continue;
                }

                // A container left empty would render as an extra blank line or list marker
                $parent = $node->parent();
                $node->detach();
                while (($parent instanceof BlockQuote || $parent instanceof ListItem || $parent instanceof ListBlock) && null === $parent->firstChild()) {
                    $node = $parent;
                    $parent = $node->parent();
                    $node->detach();
                }

                continue;
            }

            // Drop the space after the comment when there is one before it, so "a <!-- c --> b" renders as "a b"
            $previous = $node->previous();
            while ($previous instanceof Text && '' === $previous->getLiteral()) {
                $previous = $previous->previous();
            }
            $next = $node->next();
            $node->detach();
            if ($next instanceof Text && (null === $previous || ($previous instanceof Text && preg_match('/[ \t]$/', $previous->getLiteral())))) {
                $next->setLiteral(ltrim($next->getLiteral(), " \t"));
            }
        }
    }

    /**
     * Take the checkbox of a task list item out of its text, to render it with the list marker.
     */
    private function detachTaskListItemMarker(ListItem $item): ?TaskListItemMarker
    {
        $paragraph = $item->firstChild();
        if (!$paragraph instanceof Paragraph || !($marker = $paragraph->firstChild()) instanceof TaskListItemMarker) {
            return null;
        }

        $text = $marker->next();
        $marker->detach();
        if ($text instanceof Text) {
            $text->setLiteral(ltrim($text->getLiteral(), ' '));
        }

        return $marker;
    }
}
