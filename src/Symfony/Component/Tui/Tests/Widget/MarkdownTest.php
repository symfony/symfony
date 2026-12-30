<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\MarkdownWidget;

#[IgnoreDeprecations('League\\\\CommonMark\\\\Util\\\\ArrayCollection')]
class MarkdownTest extends TestCase
{
    public function testRenderEmpty()
    {
        $md = $this->createMarkdown('');
        $lines = $md->render(new RenderContext(40, 24));

        $this->assertSame([], $lines);
    }

    /**
     * @param list<string> $expectedSubstrings substrings to find in the joined output
     */
    #[DataProvider('markdownElementProvider')]
    public function testRenderElement(string $markdown, int $width, array $expectedSubstrings)
    {
        $md = $this->createMarkdown($markdown);
        $lines = $md->render(new RenderContext($width, 24));

        $content = implode("\n", $lines);
        foreach ($expectedSubstrings as $expected) {
            $this->assertStringContainsString($expected, $content);
        }
    }

    /**
     * @return iterable<string, array{string, int, list<string>}>
     */
    public static function markdownElementProvider(): iterable
    {
        yield 'plain text' => ['Hello World', 40, ['Hello World']];
        yield 'heading' => ['# Heading', 40, ['Heading']];
        yield 'bold (ANSI code)' => ['This is **bold** text', 60, ["\x1b[1m", 'bold']];
        yield 'italic (ANSI code)' => ['This is *italic* text', 60, ["\x1b[3m"]];
        yield 'inline code' => ['Use `code` here', 60, ['code']];
        yield 'code block' => ["```php\necho 'hello';\n```", 40, ['echo']];
        yield 'blockquote' => ['> This is a quote', 40, ['This is a quote']];
        yield 'unordered list' => ["- Item 1\n- Item 2", 40, ['Item 1', 'Item 2']];
        yield 'horizontal rule' => ['---', 40, ['─']];
        yield 'table' => ["| A | B |\n| - | - |\n| 1 | 2 |", 40, ['A', '1', '┌']];
        yield 'link' => ['[Click here](https://example.com)', 60, ['Click here', 'example.com']];
    }

    #[DataProvider('linkProvider')]
    public function testLinkUrlIsShownOnce(string $markdown, string $expected)
    {
        $lines = $this->createMarkdown($markdown)->render(new RenderContext(80, 24));

        $this->assertSame([$expected], array_map(AnsiUtils::stripAnsiCodes(...), $lines));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function linkProvider(): iterable
    {
        yield 'bare URL' => ['See https://example.com for more', 'See https://example.com for more'];
        yield 'URL in angle brackets' => ['See <https://example.com> for more', 'See https://example.com for more'];
        yield 'bare email' => ['Ask me@example.com for more', 'Ask me@example.com for more'];
        yield 'email in angle brackets' => ['Ask <me@example.com> for more', 'Ask me@example.com for more'];
        yield 'text equal to the URL' => ['[https://example.com](https://example.com)', 'https://example.com'];
        yield 'styled text equal to the URL' => ['[https://**example**.com](https://example.com)', 'https://example.com'];
        yield 'other text' => ['[Click here](https://example.com)', 'Click here (https://example.com)'];
        yield 'other URL as text' => ['[https://example.com](https://example.org)', 'https://example.com (https://example.org)'];
        yield 'bare domain' => ['See www.example.com', 'See www.example.com (http://www.example.com)'];
    }

    /**
     * @param list<string> $expected the rows without their styles, with the hyperlinks as {URL|text}
     */
    #[DataProvider('clickableLinkProvider')]
    public function testLinkIsClickable(string $markdown, int $columns, array $expected)
    {
        $lines = $this->createMarkdown($markdown)->render(new RenderContext($columns, 24));

        $this->assertSame($expected, self::showHyperlinks($lines));
    }

    /**
     * @return iterable<string, array{string, int, list<string>}>
     */
    public static function clickableLinkProvider(): iterable
    {
        yield 'text and URL' => ['See [the docs](https://x.org/a), now', 60, ['See {https://x.org/a|the docs (https://x.org/a)}, now']];
        yield 'bare URL' => ['See https://x.org/a now', 60, ['See {https://x.org/a|https://x.org/a} now']];
        yield 'bare domain' => ['See www.x.org', 60, ['See {http://www.x.org|www.x.org (http://www.x.org)}']];
        yield 'bare email' => ['Ask me@x.org now', 60, ['Ask {mailto:me@x.org|me@x.org} now']];
        yield 'bold and code in the text' => ['[a **b** `c` d](https://x.org)', 60, ['{https://x.org|a b c d (https://x.org)}']];
        yield 'same URL twice' => ['[a](https://x.org) [b](https://x.org)', 60, ['{https://x.org|a (https://x.org)} {https://x.org|b (https://x.org)}']];
        yield 'over several rows' => ['See [the docs](https://x.org/some/path) now', 14, [
            'See {https://x.org/some/path|the docs}',
            '{https://x.org/some/path|(https://x.org}',
            '{https://x.org/some/path|/some/path)}',
            'now',
        ]];
        yield 'line break in the text' => ["[the\ndocs](https://x.org)", 60, ['{https://x.org|the}', '{https://x.org|docs (https://x.org)}']];
        yield 'after a zero-width space' => ["ab\u{200B}[https://x.org/a](https://x.org/a)", 15, ['ab', '{https://x.org/a|https://x.org/a}']];
        yield 'heading' => ['# [a **b** c](https://x.org)', 9, ['{https://x.org|a b c}', '{https://x.org|(https://}', '{https://x.org|x.org)}']];
        yield 'list' => ['- [a](https://x.org/b)', 12, ['• {https://x.org/b|a}', '  {https://x.org/b|(https://x}', '  {https://x.org/b|.org/b)}']];
        yield 'blockquote' => ['> [a](https://x.org/b)', 12, ['│ {https://x.org/b|a}', '│ {https://x.org/b|(https://x}', '│ {https://x.org/b|.org/b)}']];
        yield 'table' => ["| a | b |\n|---|---|\n| https://x.org/b | c |", 18, [
            '┌────────────┬───┐',
            '│ a          │ b │',
            '├────────────┼───┤',
            '│ {https://x.org/b|https://x.} │ c │',
            '│ {https://x.org/b|org/b}      │   │',
            '└────────────┴───┘',
        ]];
        yield 'non-ASCII URL' => ['https://x.org/é', 60, ['{https://x.org/%C3%A9|https://x.org/é}']];
        yield 'no URL' => ['[a]()', 60, ['a ()']];
        yield 'fragment' => ['[a](#b)', 60, ['a (#b)']];
        yield 'relative path' => ['[a](../b.md)', 60, ['a (../b.md)']];
        yield 'absolute path' => ['[a](/b.md)', 60, ['a (/b.md)']];
        yield 'line of a file' => ['[a](README.md:12)', 60, ['a (README.md:12)']];
        yield 'host and port' => ['[a](localhost:80/b)', 60, ['a (localhost:80/b)']];
        yield 'Windows path' => ['[a](C:/b.md)', 60, ['a (C:/b.md)']];
    }

    public function testLinkOverSeveralRowsHasOneId()
    {
        $markdown = 'See [the docs](https://x.org/some/path) or [this](https://x.org/other)';
        $lines = $this->createMarkdown($markdown)->render(new RenderContext(14, 24));

        preg_match_all('/\x1b\]8;id=([^;]+);([^\x07]+)\x07/', implode('', $lines), $matches, \PREG_SET_ORDER);
        $ids = [];
        foreach ($matches as [, $id, $url]) {
            $ids[$url][] = $id;
        }

        $this->assertSame(['https://x.org/some/path', 'https://x.org/other'], array_keys($ids));
        $this->assertGreaterThan(1, \count($ids['https://x.org/some/path']));
        $this->assertCount(1, array_unique($ids['https://x.org/some/path']));
        $this->assertNotContains($ids['https://x.org/some/path'][0], $ids['https://x.org/other']);
        $this->assertSame($lines, $this->createMarkdown($markdown)->render(new RenderContext(14, 24)));
    }

    public function testRenderUnattachedUsesDefaultElementStyles()
    {
        $md = new MarkdownWidget("# Hello\n\nsome **bold** and *italic* text");
        $lines = $md->render(new RenderContext(60, 24));
        $content = implode("\n", $lines);

        $this->assertStringContainsString("\x1b[1m", $content);
        $this->assertStringContainsString("\x1b[3m", $content);
        $this->assertStringContainsString('Hello', $content);
        $this->assertStringNotContainsString('# Hello', AnsiUtils::stripAnsiCodes($content));
    }

    public function testRenderWithPadding()
    {
        $md = $this->createMarkdown('Hello');
        $md->setStyle(Style::padding([1, 2]));
        $lines = $this->renderThroughRenderer($md, 40, 24);

        // Should have top + content + bottom = 3 lines
        $this->assertCount(3, $lines);
    }

    public function testAllLinesRespectWidth()
    {
        $text = "# Heading\n\nThis is a paragraph with **bold** and *italic* text.\n\n- List item 1\n- List item 2\n\n| A | B |\n| - | - |\n| 1 | 2 |\n\n> Blockquote";
        $md = $this->createMarkdown($text)->setStyle(Style::padding([0, 1]));
        $width = 50;
        $lines = $this->renderThroughRenderer($md, $width, 24);

        foreach ($lines as $i => $line) {
            $lineWidth = AnsiUtils::visibleWidth($line);
            $this->assertLessThanOrEqual(
                $width,
                $lineWidth,
                \sprintf('Line %d exceeds width: %d > %d', $i, $lineWidth, $width),
            );
        }
    }

    public function testSetTextSanitizesInvalidUtf8()
    {
        // "\x80" is an invalid UTF-8 continuation byte on its own
        $md = $this->createMarkdown("Hello \x80World");
        $this->assertSame('Hello World', $md->getText());

        // Also via setText()
        $md->setText("Foo \xC0\xC1 Bar");
        $this->assertSame('Foo  Bar', $md->getText());

        // "crème café" in ISO-8859-1
        $md->setText("cr\xE8me caf\xE9");
        $this->assertSame('crme caf', $md->getText());
    }

    public function testSetTextPreservesValidUtf8()
    {
        $text = 'Hello 😀 World; café';
        $md = $this->createMarkdown($text);
        $this->assertSame($text, $md->getText());
    }

    public function testGetTextIsStableAcrossRenders()
    {
        $md = $this->createMarkdown("Hello \x80World");
        $textBefore = $md->getText();
        $md->render(new RenderContext(40, 24));
        $this->assertSame($textBefore, $md->getText());
    }

    public function testCacheInvalidation()
    {
        $md = $this->createMarkdown('Hello');
        $lines1 = $md->render(new RenderContext(40, 24));

        $md->setText('World');
        $lines2 = $md->render(new RenderContext(40, 24));

        $this->assertStringContainsString('Hello', $lines1[0]);
        $this->assertStringContainsString('World', $lines2[0]);
    }

    #[DataProvider('controlCharacterEntityProvider')]
    public function testControlCharactersWrittenAsEntitiesAreStripped(string $markdown)
    {
        $content = implode("\n", $this->createMarkdown($markdown)->render(new RenderContext(60, 24)));
        // The hyperlink of the link itself
        $content = str_replace(["\x1b]8;id=ff295cdb;https://example.com\x07", "\x1b]8;;\x07"], '', $content);

        $this->assertStringContainsString(']0;title', $content);
        $this->assertDoesNotMatchRegularExpression("/\x1b\\]|\x07|\xc2[\x80-\x9f]/", $content);
    }

    public static function controlCharacterEntityProvider(): iterable
    {
        yield 'decimal' => ['a &#27;]0;title&#7; b'];
        yield 'hexadecimal' => ['a &#x1b;]0;title&#x7; b'];
        yield 'C1' => ['a &#x9d;]0;title&#x9c; b'];
        yield 'heading' => ['# &#27;]0;title&#7;'];
        yield 'link text' => ['[&#27;]0;title&#7;](https://example.com)'];
        yield 'image text' => ['![&#27;]0;title&#7;](https://example.com)'];
        yield 'table cell' => ["| a |\n|---|\n| &#27;]0;title&#7; |"];
    }

    public function testRenderRawHtmlTags()
    {
        $md = $this->createMarkdown('Hello <b>world</b> and <system-reminder> test');
        $lines = $md->render(new RenderContext(60, 24));

        $content = implode('', $lines);
        $this->assertStringContainsString('<b>', $content);
        $this->assertStringContainsString('</b>', $content);
        $this->assertStringContainsString('<system-reminder>', $content);
        $this->assertStringContainsString('world', $content);
    }

    public function testRenderRawHtmlBlocksWithoutDroppingSurroundingText()
    {
        $md = $this->createMarkdown("before\n<div>inside</div>\nafter");
        $lines = $md->render(new RenderContext(60, 24));

        $content = implode("\n", $lines);
        $this->assertStringContainsString('before', $content);
        $this->assertStringContainsString('<div>inside</div>', $content);
        $this->assertStringContainsString('after', $content);
    }

    public function testLongLinesAreWrapped()
    {
        // Test that very long lines are properly wrapped to fit within width
        $longText = str_repeat('word ', 100);
        $md = $this->createMarkdown($longText)->setStyle(Style::padding([0, 1]));

        $width = 80;
        $lines = $this->renderThroughRenderer($md, $width, 24);

        foreach ($lines as $i => $line) {
            $lineWidth = AnsiUtils::visibleWidth($line);
            $this->assertLessThanOrEqual(
                $width,
                $lineWidth,
                \sprintf('Line %d exceeds width: %d > %d (long text wrapping)', $i, $lineWidth, $width),
            );
        }
    }

    public function testCodeBlockWithLongLines()
    {
        // Test that code blocks with very long lines don't exceed width
        $longCode = str_repeat('x', 200);
        $text = "```\n{$longCode}\n```";
        $md = $this->createMarkdown($text)->setStyle(Style::padding([0, 1]));

        $width = 100;
        $lines = $this->renderThroughRenderer($md, $width, 24);

        foreach ($lines as $i => $line) {
            $lineWidth = AnsiUtils::visibleWidth($line);
            $this->assertLessThanOrEqual(
                $width,
                $lineWidth,
                \sprintf('Line %d exceeds width: %d > %d (code block with long line)', $i, $lineWidth, $width),
            );
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('longCodeLineProvider')]
    public function testLongCodeLineIsWrapped(string $markdown, int $columns, array $expected)
    {
        $lines = $this->createMarkdown($markdown)->render(new RenderContext($columns, 24));

        foreach ($lines as $line) {
            $this->assertSame($columns, AnsiUtils::visibleWidth($line));
        }

        $this->assertSame($expected, array_map(static fn (string $line) => rtrim(AnsiUtils::stripAnsiCodes($line)), \array_slice($lines, 1, -1)));
    }

    /**
     * @return iterable<string, array{string, int, string[]}>
     */
    public static function longCodeLineProvider(): iterable
    {
        yield 'fenced' => ["```\ncomposer require symfony/tui\n```", 20, ['  composer require', '  symfony/tui']];
        yield 'highlighted' => ["```php\n\$total = \$price + \$shipping;\n```", 20, ['  $total = $price +', '  $shipping;']];
        yield 'indented' => ['    composer require symfony/tui', 20, ['  composer require', '  symfony/tui']];
        yield 'longer than the width' => ["```\nabcdefghijklmno\n```", 12, ['  abcdefghij', '  klmno']];
        yield 'wide characters' => ["```\n日本語日本語\n```", 9, ['  日本語', '  日本語']];
        yield 'indentation and empty lines' => ["```\na\n\n    b\n```", 20, ['  a', '', '      b']];
    }

    #[DataProvider('multiLineTokenProvider')]
    public function testHighlightedTokenKeepsItsColorOnItsNextLines(string $code, int $nextRow, string $nextRowChar)
    {
        $lines = (new MarkdownWidget("```php\n".$code."\n```"))->render(new RenderContext(40, 24));

        $styles = [];
        foreach ([1 => '/', $nextRow => $nextRowChar] as $row => $char) {
            $screen = new ScreenBuffer(40, 1);
            $screen->write($lines[$row]);
            $cells = $screen->getCells()[0];
            $styles[] = $cells[array_search($char, array_column($cells, 'char'), true)]['style'];
        }

        $this->assertNotSame('', $styles[0]);
        $this->assertSame($styles[0], $styles[1]);
    }

    public static function multiLineTokenProvider(): iterable
    {
        yield 'docblock' => ["/**\n * Docblock line two\n */", 2, 'D'];
        yield 'block comment' => ["/* one\n   two */", 2, 't'];

        $docblock = "/**\n * Summary\n *\n * @param int \$x the x value\n * more text\n */";
        yield 'docblock after a tag' => [$docblock, 4, 'v'];
        yield 'docblock on the line after a tag' => [$docblock, 5, 'm'];
    }

    public function testRenderTaskListCheckboxes()
    {
        $md = $this->createMarkdown("- [x] done\n- [ ] todo that wraps onto a second line\n1. [x] first");
        $lines = array_map(AnsiUtils::stripAnsiCodes(...), $md->render(new RenderContext(24, 24)));

        $this->assertSame([
            '• [x] done',
            '• [ ] todo that wraps',
            '      onto a second line',
            '',
            '1. [x] first',
        ], array_map(rtrim(...), $lines));
    }

    public function testRenderSingleTildesAsText()
    {
        $md = $this->createMarkdown('range 5~10 and 20~30 ok, ~~gone~~');
        $line = $md->render(new RenderContext(60, 24))[0];

        $this->assertSame('range 5~10 and 20~30 ok, gone', AnsiUtils::stripAnsiCodes($line));
        $this->assertSame(1, substr_count($line, "\x1b[9m"), 'Only the double tilde strikes text through');
        $this->assertStringContainsString("\x1b[9mgone", $line);
    }

    public function testStrikethroughThatWrapsDoesNotGoOnIntoThePadding()
    {
        $md = $this->createMarkdown('~~strikethrough text that wraps~~')->setStyle(Style::padding([0, 1])->withBackground('blue'));

        $this->assertSame([
            "\x1b[44m \x1b[9mstrikethroug\x1b[29m \x1b[49m",
            "\x1b[44m \x1b[9mh text that\x1b[29m  \x1b[49m",
            "\x1b[44m \x1b[9mwraps\x1b[29m\x1b[44m        \x1b[49m",
        ], $this->renderThroughRenderer($md, 14, 24));
    }

    #[DataProvider('blockStyleAfterInlineStyleProvider')]
    public function testBlockStyleIsRestoredAfterAnInlineStyle(string $markdown, string $char, string $blockStyle)
    {
        $lines = (new MarkdownWidget($markdown))->render(new RenderContext(40, 24));
        $screen = new ScreenBuffer(40, 3);
        $screen->write($lines[0]);

        $cells = $screen->getCells()[0];
        $column = array_search($char, array_column($cells, 'char'), true);

        $this->assertSame($blockStyle, $cells[$column]['style']);
    }

    public static function blockStyleAfterInlineStyleProvider(): iterable
    {
        yield 'heading color after inline code' => ['# Use `foo` now', 'w', "\x1b[1;36m"];
        yield 'heading bold after strong' => ['# **A** b', 'b', "\x1b[1;36m"];
        yield 'quote italic after emphasis' => ['> a *b* c', 'c', "\x1b[3m"];
    }

    public function testWrappedTableCellStyleDoesNotLeakIntoTheRestOfTheRow()
    {
        $lines = (new MarkdownWidget("| a | b |\n|---|---|\n| **bold text that wraps a lot here** | x |"))->render(new RenderContext(30, 24));
        $screen = new ScreenBuffer(30, \count($lines));
        $screen->write(implode("\r\n", $lines));
        $cells = $screen->getCells()[3];

        $this->assertSame('│ bold text that wraps a │ x │', implode('', array_column($cells, 'char')));
        $this->assertSame("\x1b[1m", $cells[2]['style'], 'The wrapped text is bold');
        $this->assertSame('', $cells[24]['style'], 'The padding is not bold');
        $this->assertSame('', $cells[25]['style'], 'The border is not bold');
        $this->assertSame('', $cells[27]['style'], 'The next cell is not bold');
    }

    public function testWrappedCodeBackgroundDoesNotGoOnIntoThePadding()
    {
        $md = new MarkdownWidget('see `code text that wraps` end');
        $tui = new Tui(new StyleSheet([MarkdownWidget::class.'::code' => new Style()->withBackground('blue')]), new VirtualTerminal(30, 24));
        $tui->add($md);
        $md->setStyle(Style::padding([0, 1]));

        $this->assertSame([
            " see \e[44mcode\e[49m     ",
            " \e[44mtext that\e[49m    ",
            " \e[44mwraps\e[49m end    ",
        ], $this->renderThroughRenderer($md, 14, 24));
    }

    public function testWrappedTableCellBackgroundDoesNotLeakIntoTheRestOfTheRow()
    {
        $md = new MarkdownWidget("| a | b |\n|---|---|\n| `code text that wraps a lot here` | x |");
        $tui = new Tui(new StyleSheet([MarkdownWidget::class.'::code' => new Style()->withBackground('blue')]), new VirtualTerminal(30, 24));
        $tui->add($md);
        $lines = $md->render(new RenderContext(30, 24));
        $screen = new ScreenBuffer(30, \count($lines));
        $screen->write(implode("\r\n", $lines));
        $cells = $screen->getCells()[3];

        $this->assertSame('│ code text that wraps a │ x │', implode('', array_column($cells, 'char')));
        $this->assertSame("\x1b[44m", $cells[2]['style'], 'The wrapped code has a background');
        $this->assertSame('', $cells[24]['style'], 'The padding has no background');
        $this->assertSame('', $cells[27]['style'], 'The next cell has no background');
        $this->assertSame('', $screen->getCells()[4][0]['style'], 'The next line has no background');
    }

    public function testWrappedTableCellInABlockquoteKeepsTheQuoteStyleForTheRestOfTheRow()
    {
        $lines = (new MarkdownWidget("> | a | b |\n> |---|---|\n> | **bold text that wraps a lot here** | x |"))->render(new RenderContext(30, 24));
        $screen = new ScreenBuffer(30, \count($lines));
        $screen->write(implode("\r\n", $lines));
        $cells = $screen->getCells()[3];

        $this->assertSame('│ │ bold text that wraps │ x │', implode('', array_column($cells, 'char')));
        $this->assertSame("\x1b[1;3m", $cells[4]['style'], 'The wrapped text is bold and in the quote style');
        $this->assertSame("\x1b[3m", $cells[25]['style'], 'The border is in the quote style');
        $this->assertSame("\x1b[3m", $cells[27]['style'], 'The next cell is in the quote style');
    }

    /**
     * While the text is streamed, the closing fence of a code block arrives one character at a time.
     */
    #[DataProvider('partialClosingFenceProvider')]
    public function testPartialClosingFenceIsNotRenderedAsCode(string $markdown, string $complete)
    {
        $render = static fn (string $text): array => array_map(rtrim(...), array_map(AnsiUtils::stripAnsiCodes(...), (new MarkdownWidget($text))->render(new RenderContext(20, 24))));

        $this->assertSame($render($complete), $render($markdown));
    }

    public static function partialClosingFenceProvider(): iterable
    {
        yield 'one backtick' => ["```\necho 1;\n`", "```\necho 1;\n```"];
        yield 'two backticks' => ["```php\necho 1;\n``", "```php\necho 1;\n```"];
        yield 'tildes' => ["~~~~\nx\n~~~", "~~~~\nx\n~~~~"];
        yield 'in a list item' => ["- a\n\n  ```\n  x\n  ``", "- a\n\n  ```\n  x\n  ```"];
        yield 'in a blockquote' => ["> ```\n> x\n> ``", "> ```\n> x\n> ```"];
    }

    #[DataProvider('codeEndingWithFenceCharactersProvider')]
    public function testCodeEndingWithFenceCharactersIsKept(string $markdown, string $lastCodeLine)
    {
        $lines = (new MarkdownWidget($markdown))->render(new RenderContext(20, 24));

        $this->assertContains($lastCodeLine, array_map(rtrim(...), array_map(AnsiUtils::stripAnsiCodes(...), $lines)));
    }

    public static function codeEndingWithFenceCharactersProvider(): iterable
    {
        yield 'closed, followed by a paragraph' => ["```\nx\n``\n```\n\nafter", '  ``'];
        yield 'closed, last block' => ["```\nx\n``\n```", '  ``'];
        yield 'closed by a longer fence' => ["```\nx\n``\n````", '  ``'];
        yield 'shorter fence in a longer one' => ["````md\n```php\necho 1;\n```\n````", '  ```'];
        yield 'closed tildes' => ["~~~\nx\n~~\n~~~", '  ~~'];
        yield 'closed in a list item' => ["- a\n\n  ```\n  x\n  ``\n  ```", '    ``'];
        yield 'followed by a link reference definition' => ["```\nx\n``\n```\n\n[a]: https://example.com", '  ``'];
        yield 'unclosed, line complete' => ["```\nx\n``\n", '  ``'];
    }

    #[DataProvider('listSpacingProvider')]
    public function testLooseListItemsAreSeparatedByABlankLine(string $markdown, array $expected)
    {
        $lines = (new MarkdownWidget($markdown))->render(new RenderContext(20, 24));

        $this->assertSame($expected, array_map(rtrim(...), array_map(AnsiUtils::stripAnsiCodes(...), $lines)));
    }

    public static function listSpacingProvider(): iterable
    {
        yield 'tight list' => ["- a\n- b", ['• a', '• b']];
        yield 'loose list' => ["- a\n\n- b\n- c", ['• a', '', '• b', '', '• c']];
        yield 'loose ordered list' => ["1. a\n\n2. b", ['1. a', '', '2. b']];
        yield 'paragraphs in a loose list item' => ["1. a\n\n   b\n\n   c\n2. d", ['1. a', '', '   b', '', '   c', '', '2. d']];
        yield 'code block in a loose list item' => ["- a\n\n  ```\n  x\n  ```", ['• a', '', '  ──────────────────', '    x', '  ──────────────────']];
        yield 'nested list in a loose list item' => ["- a\n\n  - b\n  - c", ['• a', '', '  • b', '  • c']];
        yield 'paragraphs in a tight list item' => ["- a\n  b", ['• a', '  b']];
        yield 'nested list in a tight list item' => ["- a\n  - b", ['• a', '  • b']];
        yield 'empty list item' => ["1. a\n2.\n3. c", ['1. a', '2.', '3. c']];
        yield 'empty first and last list items' => ["-\n- b\n-", ['•', '• b', '•']];
        yield 'empty loose list item' => ["- a\n\n-\n\n- c", ['• a', '', '•', '', '• c']];
        yield 'empty nested list item' => ["- a\n  - b\n  -\n  - c", ['• a', '  • b', '  •', '  • c']];
        yield 'empty list item in a blockquote' => ["> - a\n> -", ['│ • a', '│ •']];
    }

    #[DataProvider('htmlCommentProvider')]
    public function testHtmlCommentsAreHidden(string $markdown, string $withoutComments)
    {
        $render = static fn (string $text): array => array_map(rtrim(...), array_map(AnsiUtils::stripAnsiCodes(...), (new MarkdownWidget($text))->render(new RenderContext(60, 24))));

        $this->assertSame($render($withoutComments), $render($markdown));
    }

    public static function htmlCommentProvider(): iterable
    {
        yield 'block and inline' => ["## [1.0.0]\n\n<!-- release-notes:start -->\nFixed a bug.\n\nSee <!-- todo: link --> the docs.", "## [1.0.0]\n\nFixed a bug.\n\nSee the docs."];
        yield 'comment-only blocks' => ["<!-- start -->\n\n## [1.0.0]\n\n<!-- a -->\n\n- item\n\n<!-- b -->\n\n## [0.9.0]\n\n<!-- end -->", "## [1.0.0]\n\n- item\n\n## [0.9.0]"];
        yield 'multi-line' => ["<!--\nmulti\nline\n-->\ntext", 'text'];
        yield 'unclosed while streaming' => ["text\n\n<!-- streaming", 'text'];
        yield 'in blockquotes and list items' => ["> q\n>\n> <!-- c -->\n>\n> r\n\n- a\n\n  <!-- c -->\n\n  b\n- <!-- c --> item", "> q\n>\n> r\n\n- a\n\n  b\n- item"];
        yield 'blockquote holding only a comment' => ["a\n\n> <!-- c -->\n\nb", "a\n\nb"];
        yield 'in a heading' => ['# <!-- c --> Title', '# Title'];
        yield 'inline, no space after' => ['a <!-- c -->b', 'a b'];
        yield 'inline, no space before' => ['a<!-- c --> b', 'a b'];
        yield 'two inline comments' => ['a <!-- x --> <!-- y --> b', 'a b'];
        yield 'list item holding only a comment' => ["1. a\n2. <!-- c -->\n3. b", "1. a\n2. b"];
        yield 'loose list item holding only a comment' => ["- a\n\n- <!-- c -->\n\n- b", "- a\n\n- b"];
    }

    #[DataProvider('htmlWithCommentProvider')]
    public function testHtmlIsKeptWithoutItsComments(string $markdown, array $expected)
    {
        $lines = (new MarkdownWidget($markdown))->render(new RenderContext(60, 24));

        $this->assertSame($expected, array_map(rtrim(...), array_map(AnsiUtils::stripAnsiCodes(...), $lines)));
    }

    public static function htmlWithCommentProvider(): iterable
    {
        yield 'inline tag' => ['with <tag> markers', ['with <tag> markers']];
        yield 'text after a comment' => ['<!-- c --> trailing text', ['trailing text']];
        yield 'HTML block' => ["<div>\n<!-- c -->a</div>", ['<div>', 'a</div>']];
        yield 'unclosed comment in an attribute' => ["<div title=\"<!--\">\nhello\n</div>", ['<div title="<!--">', 'hello', '</div>']];
        yield 'script' => ["<script>\nif (a <!--b) x();\n</script>", ['<script>', 'if (a <!--b) x();', '</script>']];
        yield 'comment in a script' => ["<script>\nx = '<!-- c -->';\n</script>", ['<script>', "x = '<!-- c -->';", '</script>']];
    }

    /**
     * @param string[] $lines
     *
     * @return string[]
     */
    private static function showHyperlinks(array $lines): array
    {
        return array_map(static fn (string $line): string => AnsiUtils::stripAnsiCodes(preg_replace('/\x1b\]8;id=[^;]+;([^\x07]+)\x07((?:(?!\x1b\]).)*)\x1b\]8;;\x07/u', '{$1|$2}', $line)), $lines);
    }

    /**
     * Create a MarkdownWidget attached to a Tui context so stylesheet
     * sub-element resolution (::bold, ::italic, etc.) works.
     */
    private function createMarkdown(string $text): MarkdownWidget
    {
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(terminal: $terminal);
        $md = new MarkdownWidget($text);
        $tui->add($md);

        return $md;
    }

    /**
     * A two-digit marker is four columns wide, so the item's text has four
     * fewer columns to wrap into and its continuation lines line up under it.
     */
    public function testOrderedListWithTwoDigitMarkers()
    {
        $markdown = '';
        for ($i = 1; $i <= 11; ++$i) {
            $markdown .= $i.". item text that is fairly long here\n";
        }

        $md = $this->createMarkdown($markdown);
        $lines = array_map(AnsiUtils::stripAnsiCodes(...), $md->render(new RenderContext(20, 60)));

        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(20, AnsiUtils::visibleWidth($line));
        }

        $tenth = array_search('10. item text that', $lines, true);
        $this->assertNotFalse($tenth, 'The tenth item starts a line of its own: '.implode(' / ', $lines));
        $this->assertStringStartsWith('    ', $lines[$tenth + 1], 'Continuation lines are indented under the text, not under the marker.');
    }

    /**
     * The borders are drawn from the computed column widths, so those widths
     * have to add up to the space the table was given.
     */
    public function testTableWithOneVeryWideColumnStaysInsideTheWidth()
    {
        $wide = str_repeat('W', 60);
        $markdown = "| $wide | b | c |\n|---|---|---|\n| ".str_repeat('X', 60)." | y | z |\n";

        $md = $this->createMarkdown($markdown);

        foreach ([14, 16, 20, 30] as $columns) {
            $lines = $md->render(new RenderContext($columns, 60));
            $this->assertStringStartsWith('┌', AnsiUtils::stripAnsiCodes($lines[0]));
            foreach ($lines as $line) {
                $this->assertSame($columns, AnsiUtils::visibleWidth($line), \sprintf('Every table row fills exactly %d columns.', $columns));
            }
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('narrowTableProvider')]
    public function testNarrowTableKeepsWordsAndWideCharactersWhole(string $markdown, int $columns, array $expected)
    {
        $lines = (new MarkdownWidget($markdown))->render(new RenderContext($columns, 24));

        $this->assertSame($expected, array_map(rtrim(...), array_map(AnsiUtils::stripAnsiCodes(...), $lines)));
    }

    public static function narrowTableProvider(): iterable
    {
        yield 'short word next to a long text' => ["| Id | Description |\n|---|---|\n| alpha | the first letter of the greek alphabet |", 34, [
            '┌───────┬────────────────────────┐',
            '│ Id    │ Description            │',
            '├───────┼────────────────────────┤',
            '│ alpha │ the first letter of    │',
            '│       │ the greek alphabet     │',
            '└───────┴────────────────────────┘',
        ]];
        yield 'styled word' => ["| Id | Text |\n|---|---|\n| **alpha** | one two three four |", 22, [
            '┌───────┬────────────┐',
            '│ Id    │ Text       │',
            '├───────┼────────────┤',
            '│ alpha │ one two    │',
            '│       │ three four │',
            '└───────┴────────────┘',
        ]];
        yield 'word with soft hyphens' => ["| Word | Role |\n|---|---|\n| inter\u{AD}national\u{AD}ization | configuration of widgets |", 30, [
            '┌────────────┬───────────────┐',
            '│ Word       │ Role          │',
            '├────────────┼───────────────┤',
            '│ inter-     │ configuration │',
            '│ national-  │ of widgets    │',
            '│ ization    │               │',
            '└────────────┴───────────────┘',
        ]];
        yield 'wide character next to a word that does not fit' => ["| Flag | 值 |\n|---|---|\n| ENABLE_EXPERIMENTAL_FEATURE | 否 |", 24, [
            '┌─────────────────┬────┐',
            '│ Flag            │ 值 │',
            '├─────────────────┼────┤',
            '│ ENABLE_EXPERIME │ 否 │',
            '│ NTAL_FEATURE    │    │',
            '└─────────────────┴────┘',
        ]];
        yield 'no-break space' => ["| Id | Text |\n|---|---|\n| 10\u{a0}km | one two three four |", 22, [
            '┌───────┬────────────┐',
            '│ Id    │ Text       │',
            '├───────┼────────────┤',
            "│ 10\u{a0}km │ one two    │",
            '│       │ three four │',
            '└───────┴────────────┘',
        ]];
        yield 'words next to a URL that does not fit' => ["| Link | Text |\n|---|---|\n| https://example.com/some/long/path | some configuration |", 33, [
            '┌───────────────┬───────────────┐',
            '│ Link          │ Text          │',
            '├───────────────┼───────────────┤',
            '│ https://examp │ some          │',
            '│ le.com/some/l │ configuration │',
            '│ ong/path      │               │',
            '└───────────────┴───────────────┘',
        ]];
        yield 'text that breaks between any two characters' => ["| Id | 説明 |\n|---|---|\n| alpha | 日本語の長い説明 |", 20, [
            '┌───────┬──────────┐',
            '│ Id    │ 説明     │',
            '├───────┼──────────┤',
            '│ alpha │ 日本語の │',
            '│       │ 長い説明 │',
            '└───────┴──────────┘',
        ]];
        yield 'words next to text that breaks between any two characters' => ["| Id | 説明 |\n|---|---|\n| alpha beta gamma | 日本語の長い説明 |", 27, [
            '┌─────────────┬───────────┐',
            '│ Id          │ 説明      │',
            '├─────────────┼───────────┤',
            '│ alpha beta  │ 日本語の  │',
            '│ gamma       │ 長い説明  │',
            '└─────────────┴───────────┘',
        ]];
        yield 'wide character wider than its share of the width' => ["| 是 | ab | cd |\n|---|---|---|\n| 否 | ef | gh |", 14, [
            '┌────┬───┬───┐',
            '│ 是 │ a │ c │',
            '│    │ b │ d │',
            '├────┼───┼───┤',
            '│ 否 │ e │ g │',
            '│    │ f │ h │',
            '└────┴───┴───┘',
        ]];
        yield 'no room for a wide character in each column' => ["| 是 | 否 |\n|---|---|\n| 日 | 本 |", 10, [
            '是 | 否',
            '日 | 本',
        ]];
    }

    /**
     * Render a widget through the Renderer pipeline to get full chrome applied.
     *
     * @return string[]
     */
    private function renderThroughRenderer(MarkdownWidget $widget, int $columns, int $rows): array
    {
        $renderer = new Renderer();

        return $renderer->renderWidgetLines($widget, new RenderContext($columns, $rows))->toArray();
    }
}
