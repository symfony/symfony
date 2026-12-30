<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Ansi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\TextWrapper;

class TextWrapperTest extends TestCase
{
    public function testAStyledUnderlineContinuesOnTheWrappedLines()
    {
        $lines = TextWrapper::wrapTextWithAnsi("\x1b[4:3mcurly underline that wraps\x1b[4:0m", 10);

        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            $this->assertStringStartsWith("\x1b[4:3m", $line);
        }
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('wrapBasicProvider')]
    public function testWrapBasic(string $input, int $width, array $expected)
    {
        $this->assertSame($expected, TextWrapper::wrapTextWithAnsi($input, $width));
    }

    /**
     * @return iterable<string, array{string, int, string[]}>
     */
    public static function wrapBasicProvider(): iterable
    {
        yield 'short line fits' => ['Hello', 20, ['Hello']];
        yield 'empty string' => ['', 20, ['']];
        yield 'long line wraps at word boundary' => ['Hello World', 5, ['Hello', 'World']];
        yield 'ASCII word runs stop at spaces and before Unicode' => ['ab._9 cd/EF áZ', 5, ['ab._9', 'cd/EF', 'áZ']];
        yield 'long word fills the last line' => ['abcdefgh x', 4, ['abcd', 'efgh', 'x']];
        yield 'next word fits on the last line' => ['abcdef x', 4, ['abcd', 'ef x']];
        yield 'long word inherits underline' => ["\x1b[4ma abcdefgh", 4, ["\x1b[4ma\x1b[24m", "\x1b[4mabcd\x1b[24m", "\x1b[4mefgh"]];
        yield 'newlines preserved' => ["Hello\nWorld", 20, ['Hello', 'World']];
        yield 'CRLF line endings' => ["Hello\r\nWorld", 20, ['Hello', 'World']];
        yield 'CR line endings' => ["Hello\rWorld\r", 20, ['Hello', 'World', '']];
        yield 'mixed line endings' => ["a\r\nb\rc\nd", 20, ['a', 'b', 'c', 'd']];
        yield 'CR line endings with invalid width' => ["Hello\r\nWorld", 0, ['Hello', 'World']];
        yield 'multiple spaces preserved' => ['Hello   World', 20, ['Hello   World']];
    }

    public function testPrintableAsciiChunksPreserveTextAndByteRanges()
    {
        $this->assertSame([
            ['text' => 'alpha ', 'start_index' => 0, 'end_index' => 6],
            ['text' => 'beta!', 'start_index' => 6, 'end_index' => 11],
        ], TextWrapper::wrapLineIntoChunks('alpha beta!', 6));
    }

    public function testWrapWithAnsiCodes()
    {
        $styled = "\x1b[31mHello World\x1b[0m";
        $lines = TextWrapper::wrapTextWithAnsi($styled, 5);

        $this->assertCount(2, $lines);
        // Each line should have <= 5 visible width
        $this->assertLessThanOrEqual(5, AnsiUtils::visibleWidth($lines[0]));
        $this->assertLessThanOrEqual(5, AnsiUtils::visibleWidth($lines[1]));
    }

    public function testWrapWhitespaceOnlyLineWithTrailingAnsiCodeRespectsWidth()
    {
        // A syntax highlighter emits a color code around an indentation-only line
        // and closes it with a reset. The trailing reset must not keep the
        // whitespace from being trimmed, which would exceed the requested width.
        $styled = "\x1b[38;5;245m".str_repeat(' ', 82)."\x1b[0m";
        $lines = TextWrapper::wrapTextWithAnsi($styled, 79);

        foreach ($lines as $i => $line) {
            $this->assertLessThanOrEqual(79, AnsiUtils::visibleWidth($line), \sprintf('Line %d exceeds width: width=%d', $i, AnsiUtils::visibleWidth($line)));
        }
    }

    public function testWrapAnsiCodesPreservedAcrossLines()
    {
        // Bold text that wraps
        $styled = "\x1b[1mHello World\x1b[0m";
        $lines = TextWrapper::wrapTextWithAnsi($styled, 6);

        // Second line should also have the bold code
        $this->assertStringContainsString("\x1b[1m", $lines[0]);
    }

    public function testWrapVeryLongWord()
    {
        $lines = TextWrapper::wrapTextWithAnsi('Supercalifragilistic', 5);

        // Should break the word into multiple lines
        $this->assertGreaterThan(1, \count($lines));

        // Each line should be <= 5 visible chars
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(5, AnsiUtils::visibleWidth($line));
        }
    }

    public function testAllLinesRespectWidth()
    {
        $text = 'This is a longer text that should be wrapped properly across multiple lines without exceeding the width.';
        $width = 20;
        $lines = TextWrapper::wrapTextWithAnsi($text, $width);

        foreach ($lines as $i => $line) {
            $lineWidth = AnsiUtils::visibleWidth($line);
            $this->assertLessThanOrEqual(
                $width,
                $lineWidth,
                \sprintf('Line %d exceeds width: "%s" (width=%d)', $i, $line, $lineWidth),
            );
        }
    }

    // --- wrapLineIntoChunks tests ---

    /**
     * @param list<array{text: string, startIndex: int, endIndex: int}> $expected
     */
    #[DataProvider('chunksBasicProvider')]
    public function testChunksBasic(string $input, int $width, array $expected)
    {
        $chunks = TextWrapper::wrapLineIntoChunks($input, $width);

        $this->assertCount(\count($expected), $chunks);
        foreach ($expected as $i => $exp) {
            $this->assertSame($exp['text'], $chunks[$i]['text'], "Chunk $i text");
            $this->assertSame($exp['start_index'], $chunks[$i]['start_index'], "Chunk $i startIndex");
            $this->assertSame($exp['end_index'], $chunks[$i]['end_index'], "Chunk $i endIndex");
        }
    }

    /**
     * @return iterable<string, array{string, int, list<array{text: string, startIndex: int, endIndex: int}>}>
     */
    public static function chunksBasicProvider(): iterable
    {
        yield 'empty string' => ['', 20, [['text' => '', 'start_index' => 0, 'end_index' => 0]]];
        yield 'short line' => ['Hello', 20, [['text' => 'Hello', 'start_index' => 0, 'end_index' => 5]]];
        yield 'tab is three columns wide' => ["ab\tcd", 5, [['text' => "ab\t", 'start_index' => 0, 'end_index' => 3], ['text' => 'cd', 'start_index' => 3, 'end_index' => 5]]];
        yield 'styled line that fits' => ["\x1b[1mbold\x1b[0m", 4, [['text' => "\x1b[1mbold\x1b[0m", 'start_index' => 0, 'end_index' => 12]]];
    }

    public function testChunksWordWrap()
    {
        // "hello world" at width 6 wraps to two chunks
        $chunks = TextWrapper::wrapLineIntoChunks('hello world', 6);

        $this->assertCount(2, $chunks);

        // First chunk: "hello " (includes trailing space) at [0, 6)
        $this->assertSame(0, $chunks[0]['start_index']);
        $this->assertSame(6, $chunks[0]['end_index']);
        $this->assertStringContainsString('hello', $chunks[0]['text']);

        // Second chunk: "world" at [6, 11)
        $this->assertSame('world', $chunks[1]['text']);
        $this->assertSame(6, $chunks[1]['start_index']);
        $this->assertSame(11, $chunks[1]['end_index']);
    }

    public function testChunksMultipleWraps()
    {
        // "aa bb cc dd" at width 3 should produce 4 chunks
        $chunks = TextWrapper::wrapLineIntoChunks('aa bb cc dd', 3);

        $this->assertCount(4, $chunks);

        // Each chunk's startIndex should match the start of its word
        // (the space between words is consumed by wrapping)
        $this->assertSame(0, $chunks[0]['start_index']);
        $this->assertSame(3, $chunks[1]['start_index']);
        $this->assertSame(6, $chunks[2]['start_index']);
        $this->assertSame(9, $chunks[3]['start_index']);

        // Verify text content
        $this->assertStringContainsString('aa', $chunks[0]['text']);
        $this->assertStringContainsString('bb', $chunks[1]['text']);
        $this->assertStringContainsString('cc', $chunks[2]['text']);
        $this->assertSame('dd', $chunks[3]['text']);
    }

    public function testChunksLongWord()
    {
        // Long word that must be force-broken
        $chunks = TextWrapper::wrapLineIntoChunks('abcdefghij', 4);

        $this->assertGreaterThan(1, \count($chunks));

        // Chunks should cover the entire string
        $this->assertSame(0, $chunks[0]['start_index']);
        $this->assertSame(\strlen('abcdefghij'), $chunks[\count($chunks) - 1]['end_index']);

        // No gaps between chunks
        for ($i = 1; $i < \count($chunks); ++$i) {
            $this->assertSame($chunks[$i - 1]['end_index'], $chunks[$i]['start_index'],
                'Chunks should be contiguous for force-broken words');
        }
    }

    public function testChunksMultipleSpaces()
    {
        // "abc   def" at width 4; spaces cause wrapping
        $chunks = TextWrapper::wrapLineIntoChunks('abc   def', 4);

        // "def" should be in the last chunk starting at byte 6
        $lastChunk = $chunks[\count($chunks) - 1];
        $this->assertSame('def', $lastChunk['text']);
        $this->assertSame(6, $lastChunk['start_index']);
        $this->assertSame(9, $lastChunk['end_index']);
    }

    public function testChunksAllRespectWidth()
    {
        $text = 'This is a longer text that should be wrapped properly across multiple lines';
        $width = 15;
        $chunks = TextWrapper::wrapLineIntoChunks($text, $width);

        foreach ($chunks as $i => $chunk) {
            $visibleWidth = AnsiUtils::visibleWidth(rtrim($chunk['text']));
            $this->assertLessThanOrEqual(
                $width,
                $visibleWidth,
                \sprintf('Chunk %d exceeds width: "%s" (width=%d)', $i, $chunk['text'], $visibleWidth),
            );
        }

        // First chunk starts at 0, last chunk ends at string length
        $this->assertSame(0, $chunks[0]['start_index']);
        $this->assertSame(\strlen($text), $chunks[\count($chunks) - 1]['end_index']);
    }

    public function testChunksUtf8()
    {
        // "café world" at width 6: 'é' is 2 bytes
        $chunks = TextWrapper::wrapLineIntoChunks('café world', 6);

        $this->assertCount(2, $chunks);
        $this->assertStringContainsString('café', $chunks[0]['text']);
        // "café " is 6 bytes (c=1, a=1, f=1, é=2, space=1)
        $this->assertSame(6, $chunks[1]['start_index']);
        $this->assertSame('world', $chunks[1]['text']);
    }

    /**
     * @param list<array{text: string, start_index: int, end_index: int}> $expected
     */
    #[DataProvider('chunksWrapAtASpaceBeforeAWideCharacterProvider')]
    public function testChunksWrapAtASpaceBeforeAWideCharacter(string $input, int $width, array $expected)
    {
        $this->assertSame($expected, TextWrapper::wrapLineIntoChunks($input, $width));
    }

    /**
     * @return iterable<string, array{string, int, list<array{text: string, start_index: int, end_index: int}>}>
     */
    public static function chunksWrapAtASpaceBeforeAWideCharacterProvider(): iterable
    {
        yield 'word after a leading space' => [' aＡ', 2, [
            ['text' => ' ', 'start_index' => 0, 'end_index' => 1],
            ['text' => 'a', 'start_index' => 1, 'end_index' => 2],
            ['text' => 'Ａ', 'start_index' => 2, 'end_index' => 5],
        ]];
        yield 'word after a word that fills the width' => ['abcd efgＡ', 4, [
            ['text' => 'abcd', 'start_index' => 0, 'end_index' => 4],
            ['text' => ' ', 'start_index' => 4, 'end_index' => 5],
            ['text' => 'efg', 'start_index' => 5, 'end_index' => 8],
            ['text' => 'Ａ', 'start_index' => 8, 'end_index' => 11],
        ]];
        yield 'word that fits the width once wrapped' => ['a bcＡ', 4, [
            ['text' => 'a ', 'start_index' => 0, 'end_index' => 2],
            ['text' => 'bcＡ', 'start_index' => 2, 'end_index' => 7],
        ]];
        yield 'character wider than the width' => [' Ａ', 1, [
            ['text' => ' ', 'start_index' => 0, 'end_index' => 1],
            ['text' => 'Ａ', 'start_index' => 1, 'end_index' => 4],
        ]];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('cjkProvider')]
    public function testCjkTextBreaksBetweenCharacters(string $input, int $width, array $expected)
    {
        $this->assertSame($expected, TextWrapper::wrapTextWithAnsi($input, $width));
        $this->assertSame($expected, array_map(static fn (array $chunk): string => rtrim($chunk['text']), TextWrapper::wrapLineIntoChunks($input, $width)));
    }

    /**
     * @return iterable<string, array{string, int, list<string>}>
     */
    public static function cjkProvider(): iterable
    {
        yield 'CJK after a word' => ['This is 中文汉字测试', 12, ['This is 中文', '汉字测试']];
        yield 'word after CJK' => ['中文汉字ab', 9, ['中文汉字', 'ab']];
        yield 'kana' => ['ひらがなカタカナ', 10, ['ひらがなカ', 'タカナ']];
        yield 'CJK punctuation' => ['中文、汉字。测试', 8, ['中文、汉', '字。测试']];
        yield 'closing punctuation at the end of a line' => ['これは日本語です。次の文', 16, ['これは日本語で', 'す。次の文']];
        yield 'brackets' => ['「引用」は「これ」です', 8, ['「引用」', 'は「こ', 'れ」です']];
        yield 'opening punctuation at the end of a line' => ['引用は「これ」', 8, ['引用は', '「これ」']];
        yield 'quotes' => ['中文和“引用”', 7, ['中文和', '“引用”']];
        yield 'ASCII punctuation' => ['中文(ab)字, 字', 9, ['中文(ab)', '字, 字']];
        yield 'small kana and long vowels' => ['東京タワーとキャット', 9, ['東京タ', 'ワーと', 'キャット']];
        yield 'word after punctuation' => ['世界。world', 10, ['世界。', 'world']];
        yield 'word after full-width punctuation' => ['世界！world', 10, ['世界！', 'world']];
        yield 'percent sign' => ['増加率は100％です', 12, ['増加率は', '100％です']];
        yield 'currency sign' => ['価格は＄100です', 8, ['価格は', '＄100で', 'す']];
        yield 'percent sign after CJK' => ['成長百％', 6, ['成長', '百％']];
        yield 'currency sign before CJK' => ['価格￥百', 6, ['価格', '￥百']];
        yield 'full-width digits' => ['価格は１００です', 8, ['価格は', '１００で', 'す']];
        yield 'word joiner' => ["日本\u{2060}語日本", 5, ['日', "本\u{2060}語", '日本']];
        yield 'no-break space' => ["日本\u{A0}語日本", 5, ['日', "本\u{A0}語", '日本']];
        yield 'no other place to break' => ['日。」本', 2, ['日', '。', '」', '本']];
    }

    public function testCjkTextKeepsItsStyleAcrossBreaks()
    {
        $this->assertSame(["This is \x1b[31m中文", "\x1b[31m汉字\x1b[39m"], TextWrapper::wrapTextWithAnsi("This is \x1b[31m中文汉字\x1b[39m", 12));
    }

    public function testCjkPunctuationStaysWithItsCharacterAcrossStyles()
    {
        $this->assertSame(['中', "\x1b[31m文\x1b[39m。", '字'], TextWrapper::wrapTextWithAnsi("中\x1b[31m文\x1b[39m。字", 4));
        $this->assertSame(['中文', "\x1b[31m「字\x1b[39m"], TextWrapper::wrapTextWithAnsi("中文\x1b[31m「字\x1b[39m", 6));
    }

    public function testStyleAtACjkBreakOnlyCoversItsCharacters()
    {
        $this->assertSame(["\x1b[44m中\x1b[49m", '文'], TextWrapper::wrapTextWithAnsi("\x1b[44m中\x1b[49m文", 2));
        $this->assertSame(["\x1b[44mab\x1b[49m", '中'], TextWrapper::wrapTextWithAnsi("\x1b[44mab\x1b[49m中", 2));
        $this->assertSame(['中', "\x1b[44m文\x1b[49m"], TextWrapper::wrapTextWithAnsi("中\x1b[44m文\x1b[49m", 2));
    }

    public function testStyleAtABreakInALongWordOnlyCoversItsCharacters()
    {
        $this->assertSame(['abc', "\x1b[44mdef\x1b[49m"], TextWrapper::wrapTextWithAnsi("abc\x1b[44mdef\x1b[49m", 3));
        $this->assertSame(["\x1b[44mabc\x1b[49m", 'def'], TextWrapper::wrapTextWithAnsi("\x1b[44mabc\x1b[49mdef", 3));
    }

    public function testUnderlineAtANewlineOnlyCoversItsCharacters()
    {
        $this->assertSame(["\x1b[4mab\x1b[24m", "\x1b[4mcd\x1b[24m", "\x1b[4mef\x1b[24m", "\x1b[4mgh\x1b[24m"], TextWrapper::wrapTextWithAnsi("\x1b[4mab cd\nef gh\x1b[24m", 2));
    }

    // --- Tab as word-wrap boundary tests ---

    public function testWrapAtTabBoundaryAsciiPath()
    {
        // "Hello\tWorld": tab is 3 columns, so visible width = 5+3+5 = 13
        // At width 10, should wrap at the tab boundary
        $lines = TextWrapper::wrapTextWithAnsi("Hello\tWorld", 10);

        $this->assertCount(2, $lines);
        $this->assertSame('Hello', $lines[0]);
        $this->assertSame('World', $lines[1]);
    }

    public function testWrapAtTabBoundaryWithAnsiCodes()
    {
        // ANSI-styled text with tab: takes the ANSI-aware code path
        $styled = "\x1b[31mHello\tWorld\x1b[0m";
        $lines = TextWrapper::wrapTextWithAnsi($styled, 10);

        $this->assertCount(2, $lines);
        $this->assertSame(5, AnsiUtils::visibleWidth($lines[0]));
        $this->assertSame(5, AnsiUtils::visibleWidth($lines[1]));
        // ANSI red code should be present on both lines
        $this->assertStringContainsString("\x1b[31m", $lines[0]);
        $this->assertStringContainsString("\x1b[31m", $lines[1]);
    }

    public function testChunksWrapAtTabBoundary()
    {
        // "Hello\tWorld" at width 9: "Hello\t" is 5+3=8 cols, "World" is 5 cols
        // Total 13 cols, should wrap at the tab boundary
        $chunks = TextWrapper::wrapLineIntoChunks("Hello\tWorld", 9);

        $this->assertCount(2, $chunks);
        $this->assertStringContainsString('Hello', $chunks[0]['text']);
        $this->assertSame('World', $chunks[1]['text']);
    }

    public function testTabTreatedAsWhitespaceNotPartOfWord()
    {
        // "ab\tcd" at width 5: tab is 3 cols, so "ab\t" = 5 cols, "cd" = 2 cols
        // Without the fix, "ab\tcd" would be a single 7-col token force-broken
        // With the fix, it wraps cleanly at the tab
        $lines = TextWrapper::wrapTextWithAnsi("ab\tcd", 5);

        $this->assertCount(2, $lines);
        $this->assertSame('ab', $lines[0]);
        $this->assertSame('cd', $lines[1]);
    }

    public function testMultipleTabsAsWhitespace()
    {
        // Consecutive tabs should be grouped as whitespace
        $lines = TextWrapper::wrapTextWithAnsi("Hello\t\tWorld", 10);

        $this->assertCount(2, $lines);
        $this->assertSame('Hello', $lines[0]);
        $this->assertSame('World', $lines[1]);
    }

    public function testBreakingALongWordThatCarriesMalformedUtf8()
    {
        $word = "aaaaa\xC3\u{0301}aaaaaaaaaa";
        $lines = TextWrapper::wrapTextWithAnsi($word, 5);

        $this->assertSame($word, implode('', $lines));

        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(5, AnsiUtils::visibleWidth($line));
        }
    }

    public function testBreakingAWordOfEmojiSequences()
    {
        $thumbs = "\u{1F44D}\u{1F3FD}";

        $this->assertSame([$thumbs.$thumbs, $thumbs], TextWrapper::wrapTextWithAnsi($thumbs.$thumbs.$thumbs, 4));
    }

    public function testStyleEndingAtWrapIsNotCarriedToNextLine()
    {
        $this->assertSame(["ab \e[4mcd\e[24m", 'ef'], TextWrapper::wrapTextWithAnsi("ab \e[4mcd\e[24m ef", 5));
        $this->assertSame(["ab \e[44;4mcd\e[24;49m", 'ef'], TextWrapper::wrapTextWithAnsi("ab \e[44;4mcd\e[24;49m ef", 5));
        $this->assertSame(["ab \e[4mcd\e[24m"], TextWrapper::wrapTextWithAnsi("ab \e[4mcd\e[24m ", 5));
    }

    public function testStrikethroughIsTurnedOffAtLineEndAndOnAgainOnTheNextLine()
    {
        $this->assertSame(["aaaa \e[9mstrike\e[29m", "\e[9mme\e[29m next"], TextWrapper::wrapTextWithAnsi("aaaa \e[9mstrike me\e[29m next", 12));
        $this->assertSame(["\e[41;9mstrike\e[29m\e[49m", "\e[9;41mme\e[0m"], TextWrapper::wrapTextWithAnsi("\e[41;9mstrike me\e[0m", 6));
    }

    public function testBackgroundIsTurnedOffAtLineEndAndOnAgainOnTheNextLine()
    {
        $this->assertSame(["\e[41mred bg\e[49m", "\e[41mme\e[49m"], TextWrapper::wrapTextWithAnsi("\e[41mred bg me\e[49m", 8));
        $this->assertSame(["\e[41mab\e[49m", "\e[41mcd\e[49m"], TextWrapper::wrapTextWithAnsi("\e[41mab\ncd\e[49m", 8));
    }

    public function testInverseIsTurnedOffAtLineEndAndOnAgainOnTheNextLine()
    {
        $this->assertSame(["\e[7minverse\e[27m", "\e[7mme\e[27m"], TextWrapper::wrapTextWithAnsi("\e[7minverse me\e[27m", 8));
    }

    public function testLineBeforeALongWordIsTrimmedBeforeTheLineEndReset()
    {
        $this->assertSame(["aaa\e[4m\e[24m", "\e[4mabcdefghi\e[24m", "\e[4mj\e[24m"], TextWrapper::wrapTextWithAnsi("aaa\e[4m    abcdefghij\e[24m", 9));
        $this->assertSame(["aaa\e[9m\e[29m", "\e[9mabcdefghi\e[29m", "\e[9mj\e[29m"], TextWrapper::wrapTextWithAnsi("aaa\e[9m    abcdefghij\e[29m", 9));
    }

    public function testStyleStartingInWhitespaceAtWrapGoesOnWithNextWord()
    {
        $this->assertSame(["ab\e[1m", "\e[1mef\e[22m"], TextWrapper::wrapTextWithAnsi("ab \e[1m ef\e[22m", 3));
    }

    public function testLinkThatWrapsIsClosedAndReopenedOnEachLine()
    {
        $this->assertSame(
            ["see \e]8;;https://x.org\x07the\e]8;;\x07", "\e]8;;https://x.org\x07link text\e]8;;\x07", 'end'],
            TextWrapper::wrapTextWithAnsi("see \e]8;;https://x.org\x07the link text\e]8;;\x07 end", 10),
        );
        $this->assertSame(
            ["\e]8;;https://x.org\x07\e[4mthe link\e[24m\e]8;;\x07", "\e[4m\e]8;;https://x.org\x07text\e[24m\e]8;;\x07 end"],
            TextWrapper::wrapTextWithAnsi("\e]8;;https://x.org\x07\e[4mthe link text\e[24m\e]8;;\x07 end", 10),
        );
    }

    public function testLinkEndingAtWrapIsNotReopenedOnNextLine()
    {
        $this->assertSame(["ab \e]8;;https://x.org\x07cd\e]8;;\x07", 'ef'], TextWrapper::wrapTextWithAnsi("ab \e]8;;https://x.org\x07cd\e]8;;\x07 ef", 5));
        $this->assertSame(["ab \e]8;;https://x.org\e\\cd\e]8;;\e\\", 'ef'], TextWrapper::wrapTextWithAnsi("ab \e]8;;https://x.org\e\\cd\e]8;;\e\\ ef", 5));
    }

    public function testColorsWrittenWithColonsContinueOnTheWrappedLines()
    {
        $this->assertSame(["\e[38:2::255:0:0maaa", "\e[38:2::255:0:0mbbb\e[0m"], TextWrapper::wrapTextWithAnsi("\e[38:2::255:0:0maaa bbb\e[0m", 3));
        $this->assertSame(["\e[48:5:1maaa\e[49m", "\e[48:5:1mbbb\e[0m"], TextWrapper::wrapTextWithAnsi("\e[48:5:1maaa bbb\e[0m", 3));
    }

    #[DataProvider('provideStyledTextWithALineBreakAtASpace')]
    public function testStyledTextGetsNoBlankLineAtALineBreak(string $text, array $expected)
    {
        $this->assertSame($expected, TextWrapper::wrapTextWithAnsi($text, 3));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function provideStyledTextWithALineBreakAtASpace(): iterable
    {
        yield 'before a long word' => ["\e[31mabc abcdef\e[0m", ["\e[31mabc", "\e[31mabc", "\e[31mdef\e[0m"]];
        yield 'style starting in the space' => ["abc\e[31m abcdef\e[0m", ["abc\e[31m", "\e[31mabc", "\e[31mdef\e[0m"]];
        yield 'hyperlink before a long word' => ["\e]8;;https://x.org\x07abc abcdef\e]8;;\x07", ["\e]8;;https://x.org\x07abc\e]8;;\x07", "\e]8;;https://x.org\x07abc\e]8;;\x07", "\e]8;;https://x.org\x07def\e]8;;\x07"]];
        yield 'space at the end' => ["\e[31mabc abc ", ["\e[31mabc", "\e[31mabc"]];
        yield 'space before a newline' => ["\e[31mabc \nabc", ["\e[31mabc", "\e[31mabc"]];
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('provideBreakOpportunities')]
    public function testWordsBreakAtZeroWidthSpacesAndSoftHyphens(string $input, int $width, array $expected)
    {
        $this->assertSame($expected, TextWrapper::wrapTextWithAnsi($input, $width));
    }

    /**
     * @return iterable<string, array{string, int, string[]}>
     */
    public static function provideBreakOpportunities(): iterable
    {
        yield 'zero-width space' => ["foo\u{200B}barbaz", 6, ['foo', 'barbaz']];
        yield 'zero-width space where the line does not break' => ["foo\u{200B}bar", 6, ["foo\u{200B}bar"]];
        yield 'only the last zero-width space that fits' => ["a\u{200B}b\u{200B}c", 2, ["a\u{200B}b", 'c']];
        yield 'zero-width space after a space' => ["foo \u{200B}bar", 5, ['foo', 'bar']];
        yield 'zero-width space after a word' => ["ab foo\u{200B} bar", 6, ['ab foo', 'bar']];
        yield 'zero-width space before a long word' => ["a\u{200B}bcdefg", 4, ['a', 'bcde', 'fg']];
        yield 'zero-width space at the start, before a long word' => ["\u{200B}abcdef", 4, ["\u{200B}abcd", 'ef']];
        yield 'zero-width space between a space and a long word' => ["foo \u{200B}abcde", 3, ['foo', "\u{200B}abc", 'de']];
        yield 'soft hyphen between the start of a style and a long word' => ["\e[1m\u{AD}abcdef\e[22m", 4, ["\e[1mabcd", "\e[1mef\e[22m"]];
        yield 'zero-width space between wide characters' => ["中\u{200B}文", 2, ['中', '文']];
        yield 'soft hyphens' => ["hy\u{AD}phen\u{AD}ation", 8, ['hyphen-', 'ation']];
        yield 'each soft hyphen' => ["hy\u{AD}phen\u{AD}ation", 5, ['hy-', 'phen-', 'ation']];
        yield 'soft hyphens of a line that fits' => ["hy\u{AD}phen\u{AD}ation", 11, ['hyphenation']];
        yield 'soft hyphen after another word' => ["ab hy\u{AD}phen", 6, ['ab hy-', 'phen']];
        yield 'soft hyphens of a word that fits on the next line' => ["ab hy\u{AD}phen", 5, ['ab', 'hy-', 'phen']];
        yield 'soft hyphen without room for its hyphen' => ["a hyphen\u{AD}ation", 8, ['a', 'hyphen-', 'ation']];
        yield 'soft hyphen after a word as wide as the line' => ["hyphen\u{AD}ation", 6, ['hyphen', 'ation']];
        yield 'soft hyphen before a long word' => ["co\u{AD}abcdefgh", 6, ['co-', 'abcdef', 'gh']];
        yield 'soft hyphen after a long word' => ["abcdefgh\u{AD}ijklm", 6, ['abcdef', 'gh-', 'ijklm']];
        yield 'soft hyphen at the end of a word' => ["foo\u{AD} bar", 3, ['foo', 'bar']];
        yield 'soft hyphen next to a zero-width space' => ["foo\u{AD}\u{200B}bar", 4, ['foo', 'bar']];
        yield 'only soft hyphens' => ["\u{AD}\u{AD}", 1, ['']];
        yield 'one column' => ["a\u{AD}b\u{200B}c", 1, ['a', 'b', 'c']];
        yield 'two columns' => ["a\u{AD}b\u{AD}cd", 2, ['a-', 'b-', 'cd']];
        yield 'soft hyphens on each line' => ["ab\u{AD}cd\nef\u{AD}gh", 3, ['ab-', 'cd', 'ef-', 'gh']];
        yield 'the hyphen has the style of the word' => ["\e[4mhy\u{AD}phen\e[24m", 4, ["\e[4mhy-\e[24m", "\e[4mphen\e[24m"]];
        yield 'style after a word as wide as the line' => ["\e[4mhyphen\u{AD}ation\e[24m", 6, ["\e[4mhyphen\e[24m", "\e[4mation\e[24m"]];
        yield 'soft hyphen before the end of a style' => ["first \e[1mab foo\u{AD}\e[22m", 6, ['first', "\e[1mab foo\e[22m"]];
        yield 'soft hyphen after the start of a style' => ["ab \e[1m\u{AD}foo\e[22m", 5, ["ab \e[1m", "\e[1mfoo\e[22m"]];
        yield 'zero-width space in a style' => ["\e[4mfoo\u{200B}bar\e[24m", 4, ["\e[4mfoo\e[24m", "\e[4mbar\e[24m"]];
        yield 'zero-width space before a hyperlink' => ["foo\u{200B}\e]8;;https://x.org/a\u{200B}b\u{AD}c\x07bar\e]8;;\x07", 4, ['foo', "\e]8;;https://x.org/a\u{200B}b\u{AD}c\x07bar\e]8;;\x07"]];
        yield 'not in a hyperlink target' => ["\e]8;;https://x.org/a\u{200B}b\u{AD}c\x07foo\u{AD}bar\e]8;;\x07", 4, ["\e]8;;https://x.org/a\u{200B}b\u{AD}c\x07foo-\e]8;;\x07", "\e]8;;https://x.org/a\u{200B}b\u{AD}c\x07bar\e]8;;\x07"]];
        yield 'not in the hyperlink target of a line that fits' => ["\e]8;;https://x.org/a\u{AD}b\x07foo\u{AD}bar\e]8;;\x07", 6, ["\e]8;;https://x.org/a\u{AD}b\x07foobar\e]8;;\x07"]];
    }
}
