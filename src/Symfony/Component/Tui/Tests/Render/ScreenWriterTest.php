<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Exception\LogicException;
use Symfony\Component\Tui\Exception\RenderException;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\ConcatenatedLineBuffer;
use Symfony\Component\Tui\Render\ScreenWriter;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Terminal\VirtualTerminal;

class ScreenWriterTest extends TestCase
{
    private const SYNC_START = "\x1b[?2026h";
    private const SYNC_END = "\x1b[?2026l";
    private const CLEAR_SCREEN = "\x1b[2J\x1b[3J\x1b[H";
    private const CLEAR_LINE = "\x1b[2K";
    private const HIDE_CURSOR = "\x1b[?25l";
    private const SHOW_CURSOR = "\x1b[?25h";

    public function testModeOffIgnoresRegionCountsByteForByte()
    {
        $outputs = ['', ''];
        $writers = [];
        for ($i = 0; $i < 2; ++$i) {
            $terminal = $this->createStub(TerminalInterface::class);
            $terminal->method('getColumns')->willReturn(40);
            $terminal->method('getRows')->willReturn(8);
            $terminal->method('isVirtual')->willReturn(false);
            $terminal->method('write')->willReturnCallback(static function (string $data) use (&$outputs, $i): void {
                $outputs[$i] .= $data;
            });
            $writers[] = new ScreenWriter($terminal);
        }
        foreach (self::splitFrames() as [$committed, $live, $transient]) {
            $outputs = ['', ''];
            $frame = new ArrayLineBuffer([...$committed, ...$live]);
            $writers[0]->writeFrame($frame);
            $writers[1]->writeFrame($frame, \count($committed), $transient);
            $this->assertSame($outputs[0], $outputs[1]);
        }
    }

    public function testCommittedModeStartsWithZeroCommittedRowsAndPreservesShellHistory()
    {
        $screen = new ScreenBuffer(40, 4);
        $screen->write("SHELL\r\n");
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn(4);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use ($screen, &$output): void {
            $screen->write($data);
            $output .= $data;
        });
        $writer = new ScreenWriter($terminal, committedRegions: true);
        $writer->writeFrame(new ArrayLineBuffer(['old A', 'B', 'C', 'D', 'live']));
        $this->assertSame(['SHELL'], array_map('rtrim', $screen->getScrollback()));
        $this->assertSame(['B', 'C', 'D', 'live'], array_map('rtrim', $screen->getLines()));
        $writer->writeFrame(new ArrayLineBuffer(['new A', 'B', 'C', 'D', 'live']), 4);
        $this->assertSame(['SHELL', 'new A'], array_map('rtrim', $screen->getScrollback()));
        $this->assertSame(['B', 'C', 'D', 'live'], array_map('rtrim', $screen->getLines()));
        $this->assertStringNotContainsString("\x1b[2J", $output);
        $this->assertStringNotContainsString("\x1b[3J", $output);
    }

    public function testShortSessionLiveRowsRemainAtTheOwnedBottom()
    {
        $screen = new ScreenBuffer(40, 8);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn(8);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback($screen->write(...));
        $writer = new ScreenWriter($terminal, committedRegions: true);
        $input = 'input'.AnsiUtils::cursorMarker();
        foreach ([
            [[], ['A', 'input', 'footer', '', '', '', '', ''], 3, 1],
            [['P1', 'P2', 'P3', 'P4', 'P5'], ['A', 'input', 'P1', 'P2', 'P3', 'P4', 'P5', 'footer'], 8, 1],
            [['P1'], ['A', '', '', '', '', 'input', 'P1', 'footer'], 8, 5],
            [[], ['A', '', '', '', '', '', 'input', 'footer'], 8, 6],
        ] as [$popup, $expected, $height, $cursor]) {
            $writer->writeFrame(new ArrayLineBuffer(['A', $input, ...$popup, 'footer']), 1, \count($popup));
            $this->assertSame($expected, array_map('rtrim', $screen->getLines()));
            $this->assertSame([], $screen->getScrollback());
            $this->assertSame(['line_count' => $height, 'cursor_row' => $cursor], $writer->getState());
        }
        foreach (range(2, 6) as $count) {
            $committed = \array_slice(['A', 'B', 'C', 'D', 'E', 'F'], 0, $count);
            $writer->writeFrame(new ArrayLineBuffer([...$committed, $input, 'footer']), $count);
            $this->assertSame([], $screen->getScrollback());
            $this->assertSame([...array_pad($committed, 6, ''), 'input', 'footer'], array_map('rtrim', $screen->getLines()));
        }
    }

    public function testCommittedAndLiveRegions()
    {
        $screen = new ScreenBuffer(40, 8);
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn(8);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use ($screen, &$output): void {
            $screen->write($data);
            $output .= $data;
        });
        $writer = new ScreenWriter($terminal, committedRegions: true);
        $scrolled = 0;
        $owned = 0;
        foreach (self::splitFrames() as $name => [$committed, $live, $transient]) {
            $output = '';
            $writer->writeFrame(new ArrayLineBuffer([...$committed, ...$live]), \count($committed), $transient);
            $scrolled = max($scrolled, \count($committed) - (8 - min(\count($live) - $transient, 8)));
            $owned = max($owned, min(8, \count($committed) - $scrolled + \count($live)));
            $expected = array_pad(\array_slice($committed, $scrolled), 8, '');
            $block = \array_slice($live, -8);
            $start = $owned - \count($block);
            array_splice($expected, $start, \count($block), $block);
            $this->assertSame(\array_slice($committed, 0, $scrolled), array_map('rtrim', $screen->getScrollback()), $name);
            $this->assertSame($expected, array_map('rtrim', $screen->getLines()), $name);
            $this->assertStringNotContainsString("\x1b[2J", $output, $name);
            $this->assertStringNotContainsString("\x1b[3J", $output, $name);
            $this->assertDoesNotMatchRegularExpression('/\x1b\[[0-9;]*r/', $output, $name);
        }
    }

    public function testSplitInitialGrowthPreservesShellOutput()
    {
        foreach ([true, false] as $growLive) {
            $screen = new ScreenBuffer(40, 8);
            $screen->write("shell1\r\nshell2\r\nshell3\r\n");
            $terminal = $this->createStub(TerminalInterface::class);
            $terminal->method('getColumns')->willReturn(40);
            $terminal->method('getRows')->willReturn(8);
            $terminal->method('isVirtual')->willReturn(false);
            $terminal->method('write')->willReturnCallback($screen->write(...));
            $writer = new ScreenWriter($terminal, committedRegions: true);
            for ($height = 2; $height <= 8; ++$height) {
                $lines = array_map(static fn (int $i): string => 'row'.$i, range(1, $height));
                $writer->writeFrame(new ArrayLineBuffer($lines), $growLive ? 1 : $height - 1);
                $shellScrolled = max(0, $height - 5);
                $this->assertSame(\array_slice(['shell1', 'shell2', 'shell3'], 0, $shellScrolled), array_map('rtrim', $screen->getScrollback()));
                $this->assertSame(array_pad([...\array_slice(['shell1', 'shell2', 'shell3'], $shellScrolled), ...$lines], 8, ''), array_map('rtrim', $screen->getLines()));
            }
        }
    }

    public function testSplitReplayRecomputesScrollbackWithoutCountingTransientRows()
    {
        foreach ([0, 3, 12] as $transient) {
            $screen = new ScreenBuffer(40, 8);
            $output = '';
            $terminal = $this->createStub(TerminalInterface::class);
            $terminal->method('getColumns')->willReturn(40);
            $terminal->method('getRows')->willReturn(8);
            $terminal->method('isVirtual')->willReturn(false);
            $terminal->method('write')->willReturnCallback(static function (string $data) use ($screen, &$output): void {
                $screen->write($data);
                $output .= $data;
            });
            $writer = new ScreenWriter($terminal, committedRegions: true);
            $committed = array_map(static fn (int $i): string => 'T'.$i, range(1, 20));
            $writer->writeFrame(new ArrayLineBuffer([...$committed, 'card1', 'card2', 'card3', 'input', 'footer']), 20);
            $live = ['input', ...array_fill(0, $transient, 'popup'), 'footer'];
            $writer->writeFrame(new ArrayLineBuffer([...$committed, ...$live]), 20, $transient);
            $this->assertCount(17, $screen->getScrollback());
            $writer->reset();
            $writer->writeFrame(new ArrayLineBuffer([...$committed, ...$live]), 20, $transient);
            $this->assertSame(\array_slice($committed, 0, 14), array_map('rtrim', $screen->getScrollback()));
            $writer->writeFrame(new ArrayLineBuffer([...$committed, 'input', 'footer']), 20);
            $this->assertSame([...\array_slice($committed, 14), 'input', 'footer'], array_map('rtrim', $screen->getLines()));

            // Normal frames ignore a changed scrolled-out line; replay picks it up.
            $committed[0] = 'edited';
            $output = '';
            $writer->writeFrame(new ArrayLineBuffer([...$committed, 'input', 'footer']), 20);
            $this->assertStringNotContainsString('edited', $output);
            $this->assertSame('T1', rtrim($screen->getScrollback()[0]));
            $writer->followTermuxHeightChange(8, 8);
            $writer->writeFrame(new ArrayLineBuffer([...$committed, 'input', 'footer']), 20);
            $this->assertSame('edited', rtrim($screen->getScrollback()[0]));
        }
    }

    public function testSplitWidthChangeReplaysAndOnlyLiveMarkersPositionTheCursor()
    {
        $columns = 40;
        $output = '';
        $screen = new ScreenBuffer(40, 5);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturnCallback(static function () use (&$columns): int { return $columns; });
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use ($screen, &$output): void {
            $screen->write($data);
            $output .= $data;
        });
        $writer = new ScreenWriter($terminal, committedRegions: true);
        $marker = AnsiUtils::cursorMarker();
        $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C', 'D'.$marker, 'input', 'footer']), 4);
        $this->assertStringNotContainsString(' q', $output);
        $output = '';
        $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C', 'D', 'input'.$marker, 'footer']), 4);
        $this->assertStringContainsString(' q', $output);
        $this->assertSame(['line_count' => 5, 'cursor_row' => 3], $writer->getState());
        $columns = 39;
        $output = '';
        $writer->writeFrame(new ArrayLineBuffer(['new A', 'B', 'C', 'D', 'input', 'footer']), 4);
        $this->assertStringContainsString(self::CLEAR_SCREEN, $output);
        $this->assertSame(['new A'], array_map('rtrim', $screen->getScrollback()));
        $this->assertSame(['B', 'C', 'D', 'input', 'footer'], array_map('rtrim', $screen->getLines()));
    }

    #[TestWith([39, false])]
    #[TestWith([40, true])]
    public function testRestartReplaysCommittedRowsWhenTheWidthChangedOrAFullRenderWasRequested(int $columns, bool $reset)
    {
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(40, $columns);
        $terminal->method('getRows')->willReturn(2);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use (&$output): void {
            $output .= $data;
        });
        $writer = new ScreenWriter($terminal, committedRegions: true);
        $lines = new ArrayLineBuffer(['first', 'second', 'third']);
        $writer->writeFrame($lines, 3);

        if ($reset) {
            $writer->reset();
        }
        $writer->restart();
        $output = '';
        $writer->writeFrame($lines, 3);

        $this->assertStringContainsString(self::CLEAR_SCREEN, $output);
        $this->assertStringContainsString('first', $output);
    }

    public function testRepaintScreenRewritesTheRowsInPlaceWithoutReplaying()
    {
        $screen = new ScreenBuffer(40, 5);
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use ($screen, &$output): void {
            $screen->write($data);
            $output .= $data;
        });
        $writer = new ScreenWriter($terminal, committedRegions: true);
        $lines = new ArrayLineBuffer(['A', 'B', 'C', 'D', 'input', 'footer']);
        $writer->writeFrame($lines, 4);
        $this->assertSame(['A'], array_map('rtrim', $screen->getScrollback()));

        $writer->repaintScreen();
        $output = '';
        $writer->writeFrame($lines, 4);
        $this->assertStringNotContainsString(self::CLEAR_SCREEN, $output);
        $this->assertStringNotContainsString("\r\n", $output);
        foreach (['B', 'C', 'D', 'input', 'footer'] as $row) {
            $this->assertStringContainsString($row, $output);
        }
        $this->assertSame(['A'], array_map('rtrim', $screen->getScrollback()));
        $this->assertSame(['B', 'C', 'D', 'input', 'footer'], array_map('rtrim', $screen->getLines()));

        // Only the requested frame is rewritten
        $output = '';
        $writer->writeFrame($lines, 4);
        $this->assertStringNotContainsString('footer', $output);
    }

    public function testRepaintScreenMatchesResetWithoutCommittedRegions()
    {
        $outputs = [];
        foreach (['repaintScreen', 'reset'] as $index => $method) {
            $terminal = $this->createStub(TerminalInterface::class);
            $terminal->method('getColumns')->willReturn(40);
            $terminal->method('getRows')->willReturn(5);
            $terminal->method('isVirtual')->willReturn(false);
            $terminal->method('write')->willReturnCallback(static function (string $data) use (&$outputs, $index): void {
                $outputs[$index] = ($outputs[$index] ?? '').$data;
            });
            $writer = new ScreenWriter($terminal);
            $lines = new ArrayLineBuffer(['A', 'B', 'C', 'D', 'input', 'footer']);
            $writer->writeFrame($lines);
            $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C', 'D', 'typed', 'footer']));
            $writer->{$method}();
            $writer->writeFrame($lines);
        }
        $this->assertSame($outputs[1], $outputs[0]);
        $this->assertStringContainsString("\x1b[2J", $outputs[0]);
    }

    public function testRepaintScreenErasesTheRowsBelowTheFrameAndKeepsTheCursorRow()
    {
        $screen = new ScreenBuffer(40, 8);
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn(8);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use (&$output, $screen): void {
            $output .= $data;
            $screen->write($data);
        });
        $writer = new ScreenWriter($terminal, committedRegions: true);
        $marker = AnsiUtils::cursorMarker();
        $lines = new ArrayLineBuffer(['A', 'B', 'C', 'D', 'input'.$marker, 'footer']);
        $writer->writeFrame($lines, 4);
        $this->assertSame(['line_count' => 6, 'cursor_row' => 4], $writer->getState());

        // Something else wrote below the frame and put the cursor back on the input row
        $screen->write("\x1b[7;1Hjunk\x1b[8;1Hjunk\x1b[5;1H");
        $output = '';
        $writer->repaintScreen();
        $writer->writeFrame($lines, 4);
        $this->assertStringContainsString("\x1b[B\r\x1b[J\x1b[A", $output);
        $this->assertSame([], $screen->getScrollback());
        $this->assertSame(['A', 'B', 'C', 'D', 'input', 'footer', '', ''], array_map('rtrim', $screen->getLines()));
        $this->assertSame(['line_count' => 6, 'cursor_row' => 4], $writer->getState());
    }

    #[DataProvider('nonzeroScrollOffsets')]
    public function testSplitRegionsRejectScrollOffsets(int $offset)
    {
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $writer = new ScreenWriter($terminal, committedRegions: true);
        $writer->writeFrame(new ArrayLineBuffer(['final', 'live']), 1);
        $this->expectException(LogicException::class);
        $writer->setScrollOffset($offset);
    }

    public static function nonzeroScrollOffsets(): iterable
    {
        yield [1];
        yield [-1];
    }

    public function testShortenedCommittedPrefixReplaysBeforeNewCommits()
    {
        foreach ([0, 2] as $remaining) {
            $screen = new ScreenBuffer(40, 4);
            $output = '';
            $terminal = $this->createStub(TerminalInterface::class);
            $terminal->method('getColumns')->willReturn(40);
            $terminal->method('getRows')->willReturn(4);
            $terminal->method('isVirtual')->willReturn(false);
            $terminal->method('write')->willReturnCallback(static function (string $data) use ($screen, &$output): void {
                $screen->write($data);
                $output .= $data;
            });
            $writer = new ScreenWriter($terminal, committedRegions: true);
            $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C', 'D', 'E', 'F', 'footer']), 6);
            $this->assertSame(['A', 'B', 'C'], array_map('rtrim', $screen->getScrollback()));
            $output = '';
            $prefix = \array_slice(['new A', 'new B'], 0, $remaining);
            $writer->writeFrame(new ArrayLineBuffer([...$prefix, 'footer']), $remaining);
            $this->assertStringContainsString(self::CLEAR_SCREEN, $output);
            $this->assertSame([], $screen->getScrollback());
            $this->assertSame(array_pad([...$prefix, 'footer'], 4, ''), array_map('rtrim', $screen->getLines()));
            $output = '';
            $writer->writeFrame(new ArrayLineBuffer(['new A', 'new B', 'new C', 'footer']), 3);
            $this->assertStringNotContainsString(self::CLEAR_SCREEN, $output);
            $this->assertSame([], $screen->getScrollback());
            $this->assertSame(['new A', 'new B', 'new C', 'footer'], array_map('rtrim', $screen->getLines()));
        }
    }

    public function testVirtualTerminalIgnoresRegionsByteForByte()
    {
        $legacy = new VirtualTerminal(40, 8);
        $flagged = new VirtualTerminal(40, 8);
        $legacyWriter = new ScreenWriter($legacy);
        $flaggedWriter = new ScreenWriter($flagged, committedRegions: true);
        foreach (self::splitFrames() as [$committed, $live, $transient]) {
            $lines = new ArrayLineBuffer([...$committed, ...$live]);
            $legacyWriter->writeFrame($lines);
            $flaggedWriter->writeFrame($lines, \count($committed), $transient);
            $this->assertSame($legacy->getOutput(), $flagged->getOutput());
        }
    }

    public static function splitFrames(): iterable
    {
        $lines = static fn (int $n): array => array_map(static fn (int $i): string => 'T'.$i, range(1, $n));
        $live = ['input', 'footer'];
        yield 'not full' => [$lines(3), $live, 0];
        yield 'exactly full' => [$lines(6), $live, 0];
        yield 'push' => [$lines(8), $live, 0];
        yield 'popup open' => [$lines(8), ['input', 'P1', 'P2', 'P3', 'footer'], 3];
        yield 'popup shrink' => [$lines(8), ['input', 'P1', 'footer'], 1];
        yield 'popup close' => [$lines(8), $live, 0];
        yield 'commit under popup' => [$lines(10), ['input', 'P1', 'P2', 'P3', 'footer'], 3];
        yield 'close after commit' => [$lines(10), $live, 0];
        yield 'lasting growth' => [$lines(10), ['card1', 'card2', 'card3', 'card4', ...$live], 0];
        yield 'lasting committed' => [$lines(14), $live, 0];
        yield 'lasting growth again' => [$lines(14), ['card1', 'card2', 'card3', 'card4', ...$live], 0];
        yield 'lasting vanishes' => [$lines(14), $live, 0];
        yield 'fill blanks' => [$lines(17), $live, 0];
        yield 'bulk commit' => [$lines(44), $live, 0];
        yield 'huge popup' => [$lines(44), ['input', ...array_fill(0, 12, 'popup'), 'footer'], 12];
        yield 'commit under huge popup' => [$lines(47), ['input', ...array_fill(0, 12, 'popup'), 'footer'], 12];
        yield 'huge popup closes' => [$lines(47), $live, 0];
        for ($i = 0; $i < 20; ++$i) {
            yield 'open '.$i => [$lines(47), ['input', 'popup', 'footer'], 1];
            yield 'close '.$i => [$lines(47), $live, 0];
            yield 'four '.$i => [$lines(47), ['card1', 'card2', ...$live], 0];
            yield 'three '.$i => [$lines(47), ['card1', ...$live], 0];
        }
    }

    // --- Full render (initial) ---

    public function testFirstRenderWritesAllLines()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['Line 1', 'Line 2', 'Line 3']));

        $output = $terminal->getOutput();

        // Should use synchronized output
        $this->assertStringContainsString(self::SYNC_START, $output);
        $this->assertStringContainsString(self::SYNC_END, $output);

        // Should NOT clear screen on first render
        $this->assertStringNotContainsString(self::CLEAR_SCREEN, $output);

        // All lines should be present
        $this->assertStringContainsString('Line 1', $output);
        $this->assertStringContainsString('Line 2', $output);
        $this->assertStringContainsString('Line 3', $output);

        // Plain text lines should be separated by \r\n without reset
        $this->assertStringContainsString("Line 1\r\nLine 2", $output);
    }

    public function testFirstRenderWithEmptyLines()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer([]));

        $output = $terminal->getOutput();

        // Synchronized output should still be written
        $this->assertStringContainsString(self::SYNC_START, $output);
        $this->assertStringContainsString(self::SYNC_END, $output);
    }

    public function testTabsAreWrittenAsTheSpacesTheLayoutCounted()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(["a\tb", "\x1b[31m\tc\x1b[0m", "\x1b]8;;https://example.com/?q=\t\x07\tlink\x1b]8;;\x07"]));

        $output = $terminal->getOutput();
        $spaces = str_repeat(' ', AnsiUtils::TAB_WIDTH);

        $this->assertStringContainsString('a'.$spaces.'b', $output);
        $this->assertStringContainsString("\x1b[31m".$spaces.'c', $output);
        // A tab inside an escape sequence is not the tab of a cell
        $this->assertStringContainsString("\x1b]8;;https://example.com/?q=\t\x07".$spaces.'link', $output);
    }

    public function testUnchangedLinesWithTabsAreNotRewritten()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(["tab\tline", "\x1b[31m\tred", 'Line A']));
        $terminal->clearOutput();

        $writer->writeFrame(new ArrayLineBuffer(["tab\tline", "\x1b[31m\tred", 'Line X']));

        $output = $terminal->getOutput();
        $this->assertStringContainsString('Line X', $output);
        $this->assertStringNotContainsString('line', $output);
        $this->assertStringNotContainsString('red', $output);
    }

    // --- No-op (identical lines produce no output) ---

    public function testIdenticalLinesProduceNoContentOutput()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['Hello', 'World']));

        $terminal->clearOutput();

        // Write the exact same lines again
        $writer->writeFrame(new ArrayLineBuffer(['Hello', 'World']));

        $output = $terminal->getOutput();

        // Should only contain the hide cursor call, no sync markers or content
        $this->assertStringNotContainsString(self::SYNC_START, $output);
        $this->assertStringNotContainsString('Hello', $output);
        $this->assertStringNotContainsString('World', $output);
    }

    // --- Differential render ---

    public function testFrameDiffDoesNotReadAnUnchangedPrefix()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);
        $transcript = new CountingLineBuffer(100);

        $writer->writeFrame(new ConcatenatedLineBuffer([$transcript, new ArrayLineBuffer(['footer 1'])]));
        $transcript->resetReadCount();
        $terminal->clearOutput();

        $writer->writeFrame(new ConcatenatedLineBuffer([$transcript, new ArrayLineBuffer(['footer 2'])]));

        $this->assertSame(0, $transcript->getReadCount());
        $this->assertStringContainsString('footer 2', $terminal->getOutput());
        $this->assertStringNotContainsString('transcript', $terminal->getOutput());
    }

    public function testOnlyChangedLinesAreRewritten()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['Line A', 'Line B', 'Line C']));

        $terminal->clearOutput();

        // Change only the middle line
        $writer->writeFrame(new ArrayLineBuffer(['Line A', 'Line X', 'Line C']));

        $output = $terminal->getOutput();

        // Should contain the changed line
        $this->assertStringContainsString('Line X', $output);

        // Should NOT re-write unchanged lines
        $this->assertStringNotContainsString('Line A', $output);
        $this->assertStringNotContainsString('Line C', $output);

        // Should use sync markers
        $this->assertStringContainsString(self::SYNC_START, $output);
        $this->assertStringContainsString(self::SYNC_END, $output);
    }

    public function testDifferentialRenderMultipleChangedLines()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C', 'D', 'E']));

        $terminal->clearOutput();

        // Change lines B and D
        $writer->writeFrame(new ArrayLineBuffer(['A', 'X', 'C', 'Y', 'E']));

        $output = $terminal->getOutput();

        $this->assertStringContainsString('X', $output);
        $this->assertStringContainsString('Y', $output);
        $this->assertStringNotContainsString('A'.AnsiUtils::SEGMENT_RESET, $output);
        $this->assertStringNotContainsString('E'.AnsiUtils::SEGMENT_RESET, $output);
    }

    // --- Content shrink (deleted lines are cleared) ---

    public function testContentShrinkClearsExtraLines()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['Line 1', 'Line 2', 'Line 3', 'Line 4']));

        $terminal->clearOutput();

        // Shrink to 2 lines (same first 2 lines)
        $writer->writeFrame(new ArrayLineBuffer(['Line 1', 'Line 2']));

        $output = $terminal->getOutput();

        // Should clear the deleted lines
        $this->assertStringContainsString(self::CLEAR_LINE, $output);
    }

    public function testContentShrinkWithChangedLines()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C', 'D']));

        $terminal->clearOutput();

        // Change B and remove C,D
        $writer->writeFrame(new ArrayLineBuffer(['A', 'X']));

        $output = $terminal->getOutput();

        $this->assertStringContainsString('X', $output);
        // Extra lines should be cleared
        $this->assertStringContainsString(self::CLEAR_LINE, $output);
    }

    public function testContentShrinkRewritesShiftedTrailingLines()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C', 'D']));

        $terminal->clearOutput();

        // Removing a middle line shifts the remaining tail upward, so the
        // shifted trailing lines must still be rewritten.
        $writer->writeFrame(new ArrayLineBuffer(['A', 'C', 'D']));

        $output = $terminal->getOutput();

        $this->assertStringContainsString('C', $output);
        $this->assertStringContainsString('D', $output);
        $this->assertStringContainsString(self::CLEAR_LINE, $output);
    }

    public function testContentShrinkWithOnlyDeletedLines()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C']));

        $terminal->clearOutput();

        // Keep the same lines but remove last one
        $writer->writeFrame(new ArrayLineBuffer(['A', 'B']));

        $output = $terminal->getOutput();

        // The shrink handler should clear the deleted line
        $this->assertStringContainsString(self::CLEAR_LINE, $output);
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function contentShrinkToEmptyProvider(): iterable
    {
        yield 'three lines to empty' => [['Line 1', 'Line 2', 'Line 3'], 3];
        yield 'one line to empty' => [['Only line'], 1];
    }

    /**
     * @param list<string> $initialLines
     */
    #[DataProvider('contentShrinkToEmptyProvider')]
    public function testContentShrinkToEmptyClearsAllLines(array $initialLines, int $expectedClears)
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer($initialLines));

        $terminal->clearOutput();

        $writer->writeFrame(new ArrayLineBuffer([]));

        $output = $terminal->getOutput();

        $this->assertSame($expectedClears, substr_count($output, self::CLEAR_LINE));
    }

    public function testMassiveShrinkTriggersFullRender()
    {
        $terminal = new VirtualTerminal(80, 5); // small terminal
        $writer = new ScreenWriter($terminal);

        // Build many lines (more than terminal height)
        $lines = [];
        for ($i = 0; $i < 10; ++$i) {
            $lines[] = "Line $i";
        }
        $writer->writeFrame(new ArrayLineBuffer($lines));

        $terminal->clearOutput();

        // Shrink to just the first line (unchanged) - all changes are in deleted lines
        // Extra lines (9) exceed terminal height (5), triggering full render
        $writer->writeFrame(new ArrayLineBuffer(['Line 0']));

        $output = $terminal->getOutput();

        // Should trigger a full render with clear
        $this->assertStringContainsString(self::CLEAR_SCREEN, $output);
    }

    // --- Content grow (new lines are appended) ---

    public function testContentGrowAppendsNewLines()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['A', 'B']));

        $terminal->clearOutput();

        // Add more lines
        $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C', 'D']));

        $output = $terminal->getOutput();

        // New lines should appear
        $this->assertStringContainsString('C', $output);
        $this->assertStringContainsString('D', $output);
    }

    // --- Width change triggers full re-render ---

    public function testWidthChangeTriggersFullReRender()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['Hello', 'World']));

        // Simulate resize
        $terminal->simulateResize(100, 24);
        $terminal->clearOutput();

        $writer->writeFrame(new ArrayLineBuffer(['Hello', 'World']));

        $output = $terminal->getOutput();

        // Width change should trigger full re-render with clear
        $this->assertStringContainsString(self::CLEAR_SCREEN, $output);
        $this->assertStringContainsString('Hello', $output);
        $this->assertStringContainsString('World', $output);
    }

    // --- Cursor position extraction ---

    public function testCursorMarkerIsDetectedAndStripped()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $marker = AnsiUtils::cursorMarker();
        $writer->writeFrame(new ArrayLineBuffer(["Hello{$marker}World"]));

        $output = $terminal->getOutput();

        // Marker should be stripped from the output
        $this->assertStringNotContainsString($marker, $output);

        // Both parts of the line should be present
        $this->assertStringContainsString('Hello', $output);
        $this->assertStringContainsString('World', $output);
    }

    public function testCursorPositionIsExtractedFromCorrectRow()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $marker = AnsiUtils::cursorMarker();
        // Place cursor at beginning of second line (row 1, col 0)
        $writer->writeFrame(new ArrayLineBuffer(['First line', "{$marker}Second line"]));

        $output = $terminal->getOutput();

        // Cursor should be positioned - check for column positioning escape
        // The cursor is at col 0, so the sequence is \x1b[1G (1-indexed)
        $this->assertStringContainsString("\x1b[1G", $output);

        // Marker should be stripped
        $this->assertStringNotContainsString($marker, $output);
    }

    public function testCursorIsShownWhenContentShrinkMakesItVisible()
    {
        $terminal = new VirtualTerminal(80, 2);
        $writer = new ScreenWriter($terminal);
        $marker = AnsiUtils::cursorMarker();

        $writer->writeFrame(new ArrayLineBuffer(["{$marker}Cursor", 'Second', 'Third']));
        $terminal->clearOutput();

        $writer->writeFrame(new ArrayLineBuffer(["{$marker}Cursor", 'Second']));

        $this->assertStringContainsString(self::SHOW_CURSOR, $terminal->getOutput());
    }

    // --- Cursor positioning (hardware cursor moves to correct position) ---

    public function testHardwareCursorMovesToCursorPosition()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $marker = AnsiUtils::cursorMarker();
        // Place cursor in the middle of first line (col = 5)
        $writer->writeFrame(new ArrayLineBuffer(["Hello{$marker}World", 'Other']));

        $output = $terminal->getOutput();

        // After rendering, cursor should be at row 0, col 5
        // Since hardware cursor ends at row 1 after rendering, it should move UP
        // Column should be 6 (5 + 1 for 1-indexed)
        $this->assertStringContainsString("\x1b[6G", $output);
    }

    public function testNoCursorMarkerHidesCursor()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['No cursor here']));

        $output = $terminal->getOutput();

        // Cursor should be hidden when no marker is present
        $this->assertStringContainsString(self::HIDE_CURSOR, $output);
    }

    // --- Show hardware cursor setting ---

    /**
     * @return iterable<string, array{bool, bool, string, string}>
     */
    public static function cursorVisibilityProvider(): iterable
    {
        $marker = AnsiUtils::cursorMarker();

        yield 'marker present, showHardwareCursor off' => [false, true, self::HIDE_CURSOR];
        yield 'marker present, showHardwareCursor on' => [true, true, self::SHOW_CURSOR];
        yield 'no marker, showHardwareCursor on' => [true, false, self::HIDE_CURSOR];
    }

    #[DataProvider('cursorVisibilityProvider')]
    public function testCursorVisibility(bool $showHardwareCursor, bool $hasMarker, string $expectedVisibility)
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);
        $writer->setShowHardwareCursor($showHardwareCursor);

        $marker = AnsiUtils::cursorMarker();
        $line = $hasMarker ? "Hello{$marker}World" : 'No cursor here';
        $writer->writeFrame(new ArrayLineBuffer([$line]));

        $output = $terminal->getOutput();

        $this->assertStringContainsString(self::SYNC_START.self::HIDE_CURSOR, $output);
        $this->assertStringEndsWith($expectedVisibility.self::SYNC_END, $output);
    }

    public function testDisablingShowHardwareCursorHidesCursorImmediately()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);
        $writer->setShowHardwareCursor(true);

        $terminal->clearOutput();
        $writer->setShowHardwareCursor(false);

        $output = $terminal->getOutput();

        // Disabling should immediately hide the cursor
        $this->assertStringContainsString(self::HIDE_CURSOR, $output);
    }

    // --- Line resets ---

    public function testPlainTextLinesDoNotGetReset()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['Plain text line']));

        $output = $terminal->getOutput();

        // Plain text lines (no ANSI) should NOT have any reset appended
        $this->assertStringNotContainsString('Plain text line'."\x1b[0m", $output);
        $this->assertStringNotContainsString('Plain text line'.AnsiUtils::SEGMENT_RESET, $output);
        $this->assertStringContainsString('Plain text line', $output);
    }

    public function testStyledLinesGetSgrReset()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(["\x1b[31mRed text\x1b[0m"]));

        $output = $terminal->getOutput();

        // Lines with ANSI styling should get SGR reset appended
        $this->assertStringContainsString("\x1b[31mRed text\x1b[0m\x1b[0m", $output);
        // But NOT the full SEGMENT_RESET (no OSC 8 hyperlink reset)
        $this->assertStringNotContainsString("\x1b[31mRed text\x1b[0m".AnsiUtils::SEGMENT_RESET, $output);
    }

    public function testHyperlinkLinesGetFullSegmentReset()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(["\x1b]8;;https://example.com\x07Link\x1b]8;;\x07"]));

        $output = $terminal->getOutput();

        // Lines with hyperlinks should get the full SEGMENT_RESET
        $this->assertStringContainsString("\x1b]8;;\x07".AnsiUtils::SEGMENT_RESET, $output);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function imageLineProvider(): iterable
    {
        yield 'kitty protocol' => ["prefix\x1b_Gsome-image-data\x1b\\suffix"];
        yield 'iterm2 protocol' => ["\x1b]1337;File=inline=1:data\x07"];
    }

    #[DataProvider('imageLineProvider')]
    public function testImageLinesDoNotGetReset(string $imageLine)
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer([$imageLine]));

        $output = $terminal->getOutput();

        $this->assertStringNotContainsString($imageLine.AnsiUtils::SEGMENT_RESET, $output);
        $this->assertStringContainsString($imageLine, $output);
    }

    // --- reset() clears all state ---

    public function testResetForcesFullReRender()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['First', 'Second']));

        $writer->reset();
        $terminal->clearOutput();

        // After reset, even identical lines should trigger a full re-render
        $writer->writeFrame(new ArrayLineBuffer(['First', 'Second']));

        $output = $terminal->getOutput();

        // Reset sets previousWidth to -1, which triggers widthChanged
        $this->assertStringContainsString(self::CLEAR_SCREEN, $output);
        $this->assertStringContainsString('First', $output);
        $this->assertStringContainsString('Second', $output);
    }

    public function testResetKeepsTheStateOfTheScreenUntilTheNextWrite()
    {
        $terminal = new VirtualTerminal(80, 24);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer(['A', 'B', 'C']));

        $state = $writer->getState();
        $this->assertSame(3, $state['line_count']);

        $writer->reset();
        $writer->reset();

        $this->assertSame(['line_count' => 3, 'cursor_row' => 2], $writer->getState());

        $writer->writeFrame(new ArrayLineBuffer([]));

        $this->assertSame(['line_count' => 0, 'cursor_row' => 0], $writer->getState());
    }

    // --- RenderException tests (pre-existing) ---

    public function testRenderExceptionLeavesTheTerminalUsable()
    {
        $terminal = new VirtualTerminal(20, 24);
        $screenWriter = new ScreenWriter($terminal);

        // First render: short lines that fit
        $screenWriter->writeFrame(new ArrayLineBuffer(['Hello', 'World']));

        $terminal->clearOutput();

        // Second render triggers differential path with a line that exceeds width
        try {
            $screenWriter->writeFrame(new ArrayLineBuffer(['Hello', str_repeat('X', 30)]));
            $this->fail('Expected RenderException was not thrown');
        } catch (RenderException $e) {
            $this->assertSame(1, $e->getLineNumber());
            $this->assertSame(30, $e->getLineWidth());
            $this->assertSame(20, $e->getTerminalWidth());
        }

        // The terminal must be left usable: the cursor restored, since painting hides
        // it, and synchronized output ended
        $output = $terminal->getOutput();
        $this->assertStringEndsWith(self::SHOW_CURSOR.self::SYNC_END, $output);
    }

    public function testScreenWriterCanRenderAfterRenderException()
    {
        $terminal = new VirtualTerminal(20, 24);
        $screenWriter = new ScreenWriter($terminal);

        // First render
        $screenWriter->writeFrame(new ArrayLineBuffer(['Hello', 'World']));

        // Trigger exception with oversized line
        try {
            $screenWriter->writeFrame(new ArrayLineBuffer(['Hello', str_repeat('X', 30)]));
        } catch (RenderException) {
            // expected
        }

        $terminal->clearOutput();

        // ScreenWriter should recover with a full screen-clearing re-render
        $screenWriter->writeFrame(new ArrayLineBuffer(['Hello', 'Fixed']));

        $output = $terminal->getOutput();
        $this->assertStringContainsString('Fixed', $output);
        // Verify the screen was cleared (full re-render with clear)
        $this->assertStringContainsString("\x1b[2J", $output, 'Screen should be cleared on recovery');
    }

    #[DataProvider('provideRenderExceptionScreens')]
    public function testStateAfterRenderExceptionDescribesTheScreen(array $previousLines, array $lines, array $state)
    {
        $terminal = new VirtualTerminal(20, 24);
        $screenWriter = new ScreenWriter($terminal);
        $screenWriter->writeFrame(new ArrayLineBuffer($previousLines));

        try {
            $screenWriter->writeFrame(new ArrayLineBuffer($lines));
            $this->fail('Expected RenderException was not thrown');
        } catch (RenderException) {
        }

        $this->assertSame($state, $screenWriter->getState());
    }

    public static function provideRenderExceptionScreens(): iterable
    {
        yield 'line inside the frame' => [['A', 'B', 'C'], ['A', str_repeat('X', 30), 'C'], ['line_count' => 3, 'cursor_row' => 1]];
        yield 'line below the frame' => [['A'], ['A', 'B', str_repeat('X', 30)], ['line_count' => 3, 'cursor_row' => 2]];
    }

    public function testRenderExceptionOnFirstChangedLine()
    {
        $terminal = new VirtualTerminal(20, 24);
        $screenWriter = new ScreenWriter($terminal);

        // First render
        $screenWriter->writeFrame(new ArrayLineBuffer(['Hello', 'World']));

        // The first changed line itself is oversized
        try {
            $screenWriter->writeFrame(new ArrayLineBuffer([str_repeat('X', 30), 'World']));
            $this->fail('Expected RenderException was not thrown');
        } catch (RenderException $e) {
            $this->assertSame(0, $e->getLineNumber());
        }

        $terminal->clearOutput();

        // ScreenWriter should recover with a full screen-clearing re-render
        $screenWriter->writeFrame(new ArrayLineBuffer(['Recovered', 'OK']));

        $output = $terminal->getOutput();
        $this->assertStringContainsString('Recovered', $output);
        $this->assertStringContainsString('OK', $output);
        $this->assertStringContainsString("\x1b[2J", $output, 'Screen should be cleared on recovery');
    }

    #[DataProvider('provideLinesAsWideAsTheTerminal')]
    public function testChangedLineAsWideAsTheTerminalIsWritten(string $line)
    {
        $terminal = new VirtualTerminal(20, 24);
        $screenWriter = new ScreenWriter($terminal);
        $screenWriter->writeFrame(new ArrayLineBuffer(['Hello', 'World']));
        $terminal->clearOutput();

        $screenWriter->writeFrame(new ArrayLineBuffer(['Hello', $line]));

        $this->assertStringContainsString($line, $terminal->getOutput());
    }

    public static function provideLinesAsWideAsTheTerminal(): iterable
    {
        yield 'printable ASCII' => [str_repeat('X', 20)];
        yield 'styled' => ["\x1b[1m".str_repeat('X', 20)."\x1b[22m"];
        yield 'multibyte' => [str_repeat('é', 20)];
    }

    #[DataProvider('provideShrinkingOverflowingContent')]
    public function testShrinkingOverflowingContentKeepsTheViewportAtTheBottom(array $shrunk)
    {
        $transcript = [];
        for ($i = 0; $i < 100; ++$i) {
            $transcript[] = 'transcript '.$i;
        }

        $screen = new ScreenBuffer(20, 5);
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use ($screen, &$output): void {
            $screen->write($data);
            $output .= $data;
        });
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ArrayLineBuffer([...$transcript, 'A', 'B', 'C', 'D', 'E', 'F', 'G']));
        $scrollback = $screen->getScrollback();
        $output = '';
        $writer->writeFrame(new ArrayLineBuffer([...$transcript, ...$shrunk]));

        // The terminal shows the last 5 lines of the content, whatever the shrink removed
        $this->assertSame(\array_slice([...$transcript, ...$shrunk], -5), array_map('rtrim', $screen->getLines()));
        $this->assertSame($scrollback, $screen->getScrollback());
        $this->assertStringNotContainsString("\x1b[3J", $output, 'Scrollback should be preserved');
        $this->assertStringNotContainsString("\x1b[2J", $output, 'Some terminals move a cleared screen into the scrollback');
        $this->assertStringStartsWith(self::SYNC_START.self::HIDE_CURSOR, $output);
        $this->assertStringEndsWith(self::SYNC_END, $output);
    }

    public function testShrinkingOverflowingContentDoesNotReadUnchangedPrefix()
    {
        $transcript = new CountingLineBuffer(100);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ConcatenatedLineBuffer([$transcript, new ArrayLineBuffer(['A', 'B', 'C', 'D', 'E', 'F', 'G'])]));
        $transcript->resetReadCount();
        $writer->writeFrame(new ConcatenatedLineBuffer([$transcript, new ArrayLineBuffer(['A', 'B', 'C', 'D', 'E', 'F'])]));

        $this->assertSame(0, $transcript->getReadCount());
    }

    public function testGrowingOverflowingContentDoesNotReadUnchangedPrefix()
    {
        $transcript = new CountingLineBuffer(100);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $writer = new ScreenWriter($terminal);

        $writer->writeFrame(new ConcatenatedLineBuffer([$transcript, new ArrayLineBuffer(['A', 'B', 'C', 'D', 'E', 'F'])]));
        $transcript->resetReadCount();
        $writer->writeFrame(new ConcatenatedLineBuffer([$transcript, new ArrayLineBuffer(['A', 'B', 'C', 'D', 'E', 'F', 'G'])]));

        $this->assertSame(0, $transcript->getReadCount());
    }

    public static function provideShrinkingOverflowingContent(): iterable
    {
        yield 'one trailing line removed' => [['A', 'B', 'C', 'D', 'E', 'F']];
        yield 'three trailing lines removed' => [['A', 'B', 'C', 'D']];
        yield 'two leading lines removed' => [['C', 'D', 'E', 'F', 'G']];
        yield 'all but one line removed' => [['A']];
    }

    #[DataProvider('provideOverflowingContentShrunkBelowTheScreenHeight')]
    public function testShrinkingOverflowingContentBelowTheScreenHeightKeepsTheRemainingLinesOnScreen(array $shrunk, array $next)
    {
        $screen = new ScreenBuffer(20, 5);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static fn (string $data) => $screen->write($data));

        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer(['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6']));
        $writer->writeFrame(new ArrayLineBuffer($shrunk));

        $this->assertSame(array_pad($shrunk, 5, ''), array_map(rtrim(...), $screen->getLines()));

        $writer->writeFrame(new ArrayLineBuffer($next));

        $this->assertSame(array_pad($next, 5, ''), array_map(rtrim(...), $screen->getLines()));
        $this->assertSame(['L0', 'L1'], array_map(rtrim(...), $screen->getScrollback()));
    }

    public static function provideOverflowingContentShrunkBelowTheScreenHeight(): iterable
    {
        yield 'three lines left, then one appended' => [['L0', 'L1', 'L2'], ['L0', 'L1', 'L2', 'L3']];
        yield 'one line left, then edited' => [['L0'], ['L0x']];
        yield 'nothing left, then two lines' => [[], ['M0', 'M1']];
    }

    #[DataProvider('renderPathFrames')]
    public function testRestoresTheCursorBeforeEndingSynchronizedOutput(array $first, array $second)
    {
        $marker = AnsiUtils::cursorMarker();
        $terminal = new VirtualTerminal(20, 5);
        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer($first));

        $terminal->clearOutput();
        $writer->writeFrame(new ArrayLineBuffer($second));

        $output = $terminal->getOutput();

        $this->assertStringStartsWith(self::SYNC_START.self::HIDE_CURSOR, $output);
        $this->assertStringEndsWith(self::SHOW_CURSOR.self::SYNC_END, $output);
        $this->assertSame(1, substr_count($output, self::SYNC_END));
    }

    public static function renderPathFrames(): iterable
    {
        $marker = AnsiUtils::cursorMarker();

        yield 'full render' => [[], ["a{$marker}b"]];
        yield 'differential render' => [['ab', 'cd'], ['ab', "c{$marker}e"]];
        yield 'trailing lines deleted' => [['ab', 'cd', 'ef'], ["a{$marker}b"]];
        yield 'overheight redraw' => [['a', 'b', 'c', 'd', 'e', 'f'], ['a', 'b', 'c', 'd', 'e', "f{$marker}g"]];
    }

    #[DataProvider('overheightFrames')]
    public function testOverheightFrameKeepsTheViewportInSync(array $previous, array $frame)
    {
        $screen = new ScreenBuffer(40, 5);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static fn (string $data) => $screen->write($data));

        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer($previous));
        $writer->writeFrame(new ArrayLineBuffer($frame));

        $expected = array_pad(\array_slice($frame, max(0, \count($frame) - 5), 5), 5, '');

        $this->assertSame($expected, array_map(rtrim(...), $screen->getLines()));
    }

    public static function overheightFrames(): iterable
    {
        $six = ['L0', 'L1', 'L2', 'L3', 'L4', 'L5'];

        yield 'one line appended' => [$six, [...$six, 'L6']];
        yield 'two lines appended' => [$six, [...$six, 'L6', 'L7']];
        yield 'last line edited' => [[...$six, 'L6'], [...$six, 'L6x']];
    }

    #[DataProvider('growingFrames')]
    public function testGrowingContentScrollsTheLinesLeavingTheViewportIntoTheScrollback(array $frames, array $expectedScrollback, array $expectedScreen)
    {
        $screen = new ScreenBuffer(20, 5);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static fn (string $data) => $screen->write($data));

        $writer = new ScreenWriter($terminal);
        foreach ($frames as $frame) {
            $writer->writeFrame(new ArrayLineBuffer($frame));
        }

        $this->assertSame($expectedScrollback, array_map(rtrim(...), $screen->getScrollback()));
        $this->assertSame($expectedScreen, array_map(rtrim(...), $screen->getLines()));
    }

    public static function growingFrames(): iterable
    {
        $lines = static fn (int $from, int $to): array => array_map(static fn (int $i): string => 'L'.$i, range($from, $to));

        yield 'grown past the screen at once' => [
            [$lines(0, 4), $lines(0, 8)],
            $lines(0, 3),
            $lines(4, 8),
        ];

        yield 'grown one line at a time' => [
            [$lines(0, 4), $lines(0, 5), $lines(0, 6), $lines(0, 7)],
            $lines(0, 2),
            $lines(3, 7),
        ];

        yield 'grown by more than a screen' => [
            [$lines(0, 4), $lines(0, 14)],
            $lines(0, 9),
            $lines(10, 14),
        ];

        yield 'last line edited while growing' => [
            [$lines(0, 4), [...$lines(0, 3), 'L4x', 'L5', 'L6']],
            ['L0', 'L1'],
            ['L2', 'L3', 'L4x', 'L5', 'L6'],
        ];

        yield 'grown while already overflowing' => [
            [$lines(0, 8), $lines(0, 10)],
            $lines(0, 5),
            $lines(6, 10),
        ];

        yield 'shrunk and regrown repeatedly' => [
            [$lines(0, 6), $lines(0, 5), $lines(0, 6), $lines(0, 5), $lines(0, 6)],
            $lines(0, 1),
            $lines(2, 6),
        ];

        yield 'regrown past the lines already in the scrollback' => [
            [$lines(0, 8), $lines(0, 6), $lines(0, 10)],
            $lines(0, 5),
            $lines(6, 10),
        ];

        yield 'grown further after regrowing' => [
            [$lines(0, 6), $lines(0, 5), $lines(0, 6), $lines(0, 7)],
            $lines(0, 2),
            $lines(3, 7),
        ];

        yield 'shrunk after regrowing past the lines already in the scrollback' => [
            [$lines(0, 8), $lines(0, 6), $lines(0, 10), $lines(0, 9)],
            $lines(0, 5),
            $lines(5, 9),
        ];

        yield 'shrunk after growing while overflowing' => [
            [$lines(0, 6), $lines(0, 8), $lines(0, 7)],
            $lines(0, 3),
            $lines(3, 7),
        ];

        yield 'regrown after shrinking below the screen height' => [
            [$lines(0, 6), $lines(0, 2), $lines(0, 6)],
            $lines(0, 1),
            $lines(2, 6),
        ];

        yield 'regrown one line at a time after shrinking below the screen height' => [
            [$lines(0, 6), $lines(0, 2), $lines(0, 3), $lines(0, 4), $lines(0, 5), $lines(0, 6)],
            $lines(0, 1),
            $lines(2, 6),
        ];

        yield 'line edited after coming back from the scrollback, then regrown' => [
            [$lines(0, 6), $lines(0, 5), ['L0', 'L1x', ...$lines(2, 6)]],
            ['L0', 'L1', 'L1x'],
            $lines(2, 6),
        ];

        yield 'lines removed from the scrollback, then others appended' => [
            [$lines(0, 8), $lines(0, 1), ['L0', 'L1', 'M2', 'M3', 'M4', 'M5', 'M6', 'M7', 'M8']],
            [...$lines(0, 3), 'M2', 'M3'],
            ['M4', 'M5', 'M6', 'M7', 'M8'],
        ];

        yield 'line edited above the viewport while shrinking' => [
            [$lines(0, 8), ['L0x', ...$lines(1, 7)]],
            [...$lines(0, 3), 'L0x', 'L1', 'L2'],
            $lines(3, 7),
        ];
    }

    public function testGrowingContentAfterAResetScrollsTheLinesLeavingTheViewportIntoTheScrollback()
    {
        $screen = new ScreenBuffer(20, 5);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static fn (string $data) => $screen->write($data));

        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer(['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8']));
        $writer->writeFrame(new ArrayLineBuffer(['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6']));
        $writer->reset();
        $writer->writeFrame(new ArrayLineBuffer(['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6']));
        $writer->writeFrame(new ArrayLineBuffer(['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'L7', 'L8']));

        $this->assertSame(['L0', 'L1', 'L2', 'L3'], array_map(rtrim(...), $screen->getScrollback()));
        $this->assertSame(['L4', 'L5', 'L6', 'L7', 'L8'], array_map(rtrim(...), $screen->getLines()));
    }

    public function testCursorMarkerAboveTheViewportDoesNotMoveTheCursorOffTheScreen()
    {
        $screen = new ScreenBuffer(20, 5);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static fn (string $data) => $screen->write($data));

        $lines = array_map(static fn (int $i): string => 'L'.$i, range(0, 9));
        $lines[2] .= AnsiUtils::cursorMarker();

        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer($lines));
        $lines[9] = 'L9x';
        $writer->writeFrame(new ArrayLineBuffer($lines));

        $this->assertSame(['L5', 'L6', 'L7', 'L8', 'L9x'], array_map(rtrim(...), $screen->getLines()));
    }

    #[DataProvider('provideOverflowingContentChanges')]
    public function testChangingOverflowingContentOnlyWritesTheChangedLines(bool $virtual, array $frames, string $written)
    {
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn($virtual);
        $terminal->method('write')->willReturnCallback(static function (string $data) use (&$output): void {
            $output .= $data;
        });

        $writer = new ScreenWriter($terminal);
        foreach ($frames as $frame) {
            $output = '';
            $writer->writeFrame(new ArrayLineBuffer($frame));
        }

        $this->assertSame($written, preg_replace('/\x1b\[[0-9;?]*[A-Za-z]|[\r\n]/', '', $output));
    }

    public static function provideOverflowingContentChanges(): iterable
    {
        $lines = ['L0', 'L1', 'L2', 'L3', 'L4', 'L5', 'L6'];

        yield 'grown' => [false, [$lines, [...$lines, 'L7']], 'L7'];
        yield 'grown on a virtual terminal' => [true, [$lines, [...$lines, 'L7']], 'L7'];
        yield 'last line edited after shrinking' => [false, [$lines, \array_slice($lines, 0, 6), ['L0', 'L1', 'L2', 'L3', 'L4', 'L5x']], 'L5x'];
    }

    #[DataProvider('provideTermuxHeightChanges')]
    public function testFollowsTheRowsTermuxMovesOnAHeightChange(array $steps, bool $repaints, array $expectedScrollback, array $expectedScreen)
    {
        $rows = 20;
        $screen = new ScreenBuffer(20, $rows);
        $output = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getColumns')->willReturn(20);
        $terminal->method('getRows')->willReturnCallback(static function () use (&$rows): int {
            return $rows;
        });
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use (&$screen, &$output): void {
            $screen->write($data);
            $output .= $data;
        });

        $writer = new ScreenWriter($terminal);
        $writer->writeFrame(new ArrayLineBuffer($lines = array_shift($steps)));
        $output = '';
        foreach ($steps as $step) {
            if (\is_int($step)) {
                $screen = self::resizeLikeTermux($screen, 20, $step);
                $writer->followTermuxHeightChange($rows, $step);
                $rows = $step;
            } elseif (\is_string($step)) {
                // Two height changes, "16>12", reported by a single SIGWINCH
                [$intermediate, $step] = array_map(intval(...), explode('>', $step));
                $screen = self::resizeLikeTermux(self::resizeLikeTermux($screen, 20, $intermediate), 20, $step);
                $writer->followTermuxHeightChange($rows, $step);
                $rows = $step;
            } else {
                $lines = $step;
            }
            $writer->writeFrame(new ArrayLineBuffer($lines));
        }

        $this->assertSame($repaints, str_contains($output, "\x1b[2J"));
        $this->assertSame($expectedScrollback, array_map(rtrim(...), $screen->getScrollback()));
        $this->assertSame($expectedScreen, array_map(rtrim(...), $screen->getLines()));
    }

    public static function provideTermuxHeightChanges(): iterable
    {
        $lines = static fn (int $from, int $to): array => array_map(static fn (int $i): string => 'L'.$i, range($from, $to));
        $cursor = AnsiUtils::cursorMarker();

        yield 'line removed while the screen is shorter' => [
            [$lines(1, 15), 12, $lines(1, 14), 20],
            true,
            [],
            [...$lines(1, 14), '', '', '', '', '', ''],
        ];

        yield 'content taller than the screen' => [
            [$lines(0, 29), 12, 20, $lines(0, 30), 12, [...$lines(0, 27), 'L28x', ...$lines(29, 30)], 20, $lines(0, 28), 12, 20],
            true,
            $lines(0, 8),
            $lines(9, 28),
        ];

        yield 'content taller than the screen shrunk while the screen is shorter' => [
            [$lines(0, 29), 12, $lines(0, 24), 20, $lines(0, 25)],
            true,
            $lines(0, 5),
            $lines(6, 25),
        ];

        yield 'blank rows below the cursor dropped on shrink' => [
            [[...$lines(0, 23), '', ...$lines(25, 29)], 12, [...$lines(0, 23), '', ...$lines(25, 28), 'L29x'], 20, [...$lines(0, 23), '', ...$lines(25, 30)]],
            false,
            $lines(0, 10),
            [...$lines(11, 23), '', ...$lines(25, 30)],
        ];

        yield 'blank row between non-blank rows below the cursor marker' => [
            [[...$lines(0, 19), 'L20'.$cursor, ...$lines(21, 23), '', ...$lines(25, 29)], 12, [...$lines(0, 19), 'L20'.$cursor, ...$lines(21, 23), '', ...$lines(25, 28), 'L29x'], 20, [...$lines(0, 19), 'L20'.$cursor, ...$lines(21, 23), '', ...$lines(25, 30)]],
            true,
            $lines(0, 10),
            [...$lines(11, 23), '', ...$lines(25, 30)],
        ];

        yield 'cursor pushed above the screen on shrink' => [
            [['L0', 'L1'.$cursor, ...$lines(2, 19)], 12, ['L0', 'L1'.$cursor, ...$lines(2, 18), 'L19x']],
            false,
            $lines(0, 7),
            [...$lines(8, 18), 'L19x'],
        ];

        yield 'coalesced shrinks with a blank row between non-blank rows below the cursor marker' => [
            [[...$lines(0, 19), 'L20'.$cursor, ...$lines(21, 23), '', ...$lines(25, 29)], '16>12', [...$lines(0, 19), 'L20'.$cursor, ...$lines(21, 23), '', ...$lines(25, 28), 'L29x'], 20],
            true,
            $lines(0, 9),
            [...$lines(10, 23), '', ...$lines(25, 28), 'L29x'],
        ];

        yield 'coalesced shrinks with blank rows at the bottom only' => [
            [[...$lines(0, 25), 'L26'.$cursor, '', '', ''], '16>12', [...$lines(0, 25), 'L26x'.$cursor, '', '', ''], 20],
            false,
            $lines(0, 9),
            [...$lines(10, 25), 'L26x', '', '', ''],
        ];

        yield 'content drawn after an empty frame' => [
            [$lines(1, 15), 12, $lines(1, 30), [], ['M1', 'M2', 'M3', 'M4', 'M5'], 20],
            true,
            [],
            ['M1', 'M2', 'M3', 'M4', 'M5', '', '', '', '', '', '', '', '', '', '', '', '', '', '', ''],
        ];
    }

    private static function resizeLikeTermux(ScreenBuffer $screen, int $width, int $rows): ScreenBuffer
    {
        $lines = [...array_map(AnsiUtils::stripAnsiCodes(...), $screen->getScrollback()), ...$screen->getLines()];
        $height = $screen->getHeight();
        $top = \count($lines) - $height;
        $cursorRow = (new \ReflectionProperty(ScreenBuffer::class, 'cursorRow'))->getValue($screen);

        if (0 < $shift = $height - $rows) {
            for ($row = $height - 1; $row > $cursorRow; --$row) {
                if ('' === trim($lines[$top + $row]) && 0 === --$shift) {
                    break;
                }
            }
        } else {
            $shift = -min($rows - $height, $top);
        }

        $resized = new ScreenBuffer($width, $rows);
        $resized->write(implode("\r\n", array_pad(\array_slice($lines, 0, $top + $shift + $rows), $top + $shift + $rows, '')));
        $resized->write("\x1b[".(max(0, $cursorRow - $shift) + 1).';1H');

        return $resized;
    }
}
