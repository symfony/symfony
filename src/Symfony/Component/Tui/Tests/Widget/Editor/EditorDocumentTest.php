<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget\Editor;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Widget\Editor\EditorDocument;
use Symfony\Component\Tui\Widget\Util\KillRing;

class EditorDocumentTest extends TestCase
{
    // --- Text Operations ---

    public function testSetTextReturnsWhetherStateChanged()
    {
        $doc = new EditorDocument();

        $this->assertTrue($doc->setText('hello'), 'setText should return true when text changes');
        $this->assertFalse($doc->setText('hello'), 'setText on identical text+cursor should return false');
    }

    public function testSetTextNormalizesLineEndings()
    {
        $doc = new EditorDocument();
        $doc->setText("a\r\nb\rc");

        $this->assertSame("a\nb\nc", $doc->getText());
    }

    public function testSetTextResetsCursorPosition()
    {
        $doc = new EditorDocument();
        $doc->setText("line 1\nline 2\nline 3");
        $doc->moveCursorDown();
        $doc->moveCursorDown();

        $doc->setText('new');

        $this->assertSame(0, $doc->getCursorLine());
        $this->assertSame(0, $doc->getCursorCol());
    }

    public function testSetTextClearsUndoRedoStacks()
    {
        $doc = new EditorDocument();
        $doc->insertText('A');
        $doc->insertText('B');
        $doc->undo();

        $doc->setText('new');

        $this->assertFalse($doc->undo(), 'undo stack should be cleared after setText');
        $this->assertFalse($doc->redo(), 'redo stack should be cleared after setText');
    }

    public function testInsertText()
    {
        $doc = new EditorDocument();
        $doc->insertText('Hello');

        $this->assertSame('Hello', $doc->getText());
        $this->assertSame(5, $doc->getCursorCol());
    }

    public function testInsertTextMultiline()
    {
        $doc = new EditorDocument();
        $doc->insertText("Hello\nWorld");

        $this->assertSame("Hello\nWorld", $doc->getText());
        $this->assertSame(1, $doc->getCursorLine());
        $this->assertSame(5, $doc->getCursorCol());
    }

    public function testInsertNewLine()
    {
        $doc = new EditorDocument();
        $doc->insertText('Hello');
        $doc->insertNewLine();
        $doc->insertText('World');

        $this->assertSame("Hello\nWorld", $doc->getText());
        $this->assertSame(1, $doc->getCursorLine());
    }

    public function testInsertNewLineSplitsAtCursor()
    {
        $doc = new EditorDocument();
        $doc->insertText('HelloWorld');
        // Move cursor to position 5 (after "Hello")
        $doc->moveToLineStart();
        for ($i = 0; $i < 5; ++$i) {
            $doc->moveCursorRight();
        }
        $doc->insertNewLine();

        $this->assertSame("Hello\nWorld", $doc->getText());
    }

    // --- Deletion ---

    public function testDeleteCharBackward()
    {
        $doc = new EditorDocument();
        $doc->insertText('Hello');

        $this->assertTrue($doc->deleteCharBackward());
        $this->assertSame('Hell', $doc->getText());
    }

    public function testDeleteCharBackwardAtStartOfLine()
    {
        $doc = new EditorDocument();
        $doc->setText("Hello\nWorld");
        $doc->moveCursorDown();
        $doc->moveToLineStart();

        $this->assertTrue($doc->deleteCharBackward());
        $this->assertSame('HelloWorld', $doc->getText());
    }

    public function testDeleteCharBackwardAtStartOfDocument()
    {
        $doc = new EditorDocument();
        $doc->setText('Hello');
        $doc->moveToLineStart();

        $this->assertFalse($doc->deleteCharBackward());
        $this->assertSame('Hello', $doc->getText());
    }

    public function testDeleteCharForward()
    {
        $doc = new EditorDocument();
        $doc->setText('Hello');
        $doc->moveToLineStart();

        $this->assertTrue($doc->deleteCharForward());
        $this->assertSame('ello', $doc->getText());
    }

    public function testDeleteCharForwardMergesLines()
    {
        $doc = new EditorDocument();
        $doc->setText("Hello\nWorld");
        $doc->moveToLineEnd();

        $this->assertTrue($doc->deleteCharForward());
        $this->assertSame('HelloWorld', $doc->getText());
    }

    public function testDeleteCharForwardAtEndOfDocument()
    {
        $doc = new EditorDocument();
        $doc->setText('Hello');
        $doc->moveToLineEnd();

        $this->assertFalse($doc->deleteCharForward());
    }

    public function testDeleteLine()
    {
        $doc = new EditorDocument();
        $doc->setText("Line 1\nLine 2\nLine 3");
        $doc->moveCursorDown();

        $this->assertTrue($doc->deleteLine());
        $this->assertSame("Line 1\nLine 3", $doc->getText());
    }

    public function testDeleteLineSingleEmptyLine()
    {
        $doc = new EditorDocument();

        $this->assertFalse($doc->deleteLine());
        $this->assertSame('', $doc->getText());
    }

    public function testDeleteToLineEnd()
    {
        $doc = new EditorDocument();
        $doc->setText('Hello World');
        $doc->moveToLineStart();
        for ($i = 0; $i < 5; ++$i) {
            $doc->moveCursorRight();
        }

        $this->assertTrue($doc->deleteToLineEnd());
        $this->assertSame('Hello', $doc->getText());
    }

    public function testDeleteToLineEndAtEnd()
    {
        $doc = new EditorDocument();
        $doc->setText('Hello');
        $doc->moveToLineEnd();

        $this->assertFalse($doc->deleteToLineEnd());
    }

    public function testDeleteToLineStart()
    {
        $doc = new EditorDocument();
        $doc->setText('Hello World');
        $doc->moveToLineEnd();

        $this->assertTrue($doc->deleteToLineStart());
        $this->assertSame('', $doc->getText());
    }

    public function testDeleteToLineStartAtStart()
    {
        $doc = new EditorDocument();
        $doc->setText('Hello');
        $doc->moveToLineStart();

        $this->assertFalse($doc->deleteToLineStart());
    }

    public function testDeleteWordBackward()
    {
        $doc = new EditorDocument();
        $doc->setText('hello world');
        $doc->moveToLineEnd();

        $this->assertTrue($doc->deleteWordBackward());
        $this->assertSame('hello ', $doc->getText());
    }

    public function testDeleteWordForward()
    {
        $doc = new EditorDocument();
        $doc->setText('hello world');
        $doc->moveToLineStart();

        $this->assertTrue($doc->deleteWordForward());
        $this->assertSame(' world', $doc->getText());
    }

    // --- Cursor Navigation ---

    public function testMoveCursorUpDown()
    {
        $doc = new EditorDocument();
        $doc->setText("Line 1\nLine 2\nLine 3");

        $this->assertTrue($doc->moveCursorDown());
        $this->assertSame(1, $doc->getCursorLine());

        $this->assertTrue($doc->moveCursorDown());
        $this->assertSame(2, $doc->getCursorLine());

        $this->assertFalse($doc->moveCursorDown());

        $this->assertTrue($doc->moveCursorUp());
        $this->assertSame(1, $doc->getCursorLine());

        $this->assertTrue($doc->moveCursorUp());
        $this->assertSame(0, $doc->getCursorLine());

        $this->assertFalse($doc->moveCursorUp());
    }

    public function testMoveCursorLeftRight()
    {
        $doc = new EditorDocument();
        $doc->setText('Hi');
        $doc->moveToLineStart();

        $this->assertTrue($doc->moveCursorRight());
        $this->assertSame(1, $doc->getCursorCol());

        $this->assertTrue($doc->moveCursorRight());
        $this->assertSame(2, $doc->getCursorCol());

        // At end of line but not last line; would cross if there were another line
        $this->assertFalse($doc->moveCursorRight());

        $this->assertTrue($doc->moveCursorLeft());
        $this->assertSame(1, $doc->getCursorCol());
    }

    public function testMoveCursorLeftCrossesLineBoundary()
    {
        $doc = new EditorDocument();
        $doc->setText("AB\nCD");
        $doc->moveCursorDown();
        $doc->moveToLineStart();

        $this->assertTrue($doc->moveCursorLeft());
        $this->assertSame(0, $doc->getCursorLine());
        $this->assertSame(2, $doc->getCursorCol());
    }

    public function testMoveCursorRightCrossesLineBoundary()
    {
        $doc = new EditorDocument();
        $doc->setText("AB\nCD");
        $doc->moveToLineEnd();

        $this->assertTrue($doc->moveCursorRight());
        $this->assertSame(1, $doc->getCursorLine());
        $this->assertSame(0, $doc->getCursorCol());
    }

    public function testMoveToLineStartEnd()
    {
        $doc = new EditorDocument();
        $doc->setText('Hello');
        $doc->moveToLineEnd();
        $this->assertSame(5, $doc->getCursorCol());

        $this->assertTrue($doc->moveToLineStart());
        $this->assertSame(0, $doc->getCursorCol());

        $this->assertFalse($doc->moveToLineStart());

        $this->assertTrue($doc->moveToLineEnd());
        $this->assertFalse($doc->moveToLineEnd());
    }

    public function testMoveWordBackwards()
    {
        $doc = new EditorDocument();
        $doc->setText('hello world');
        $doc->moveToLineEnd();

        $this->assertTrue($doc->moveWordBackwards());
        $this->assertSame(6, $doc->getCursorCol());
    }

    public function testMoveWordForwards()
    {
        $doc = new EditorDocument();
        $doc->setText('hello world');
        $doc->moveToLineStart();

        $this->assertTrue($doc->moveWordForwards());
        $this->assertSame(5, $doc->getCursorCol());
    }

    /**
     * @param list<array{int, int, int}> $moves Rows to move by, and the line and column the cursor ends at
     */
    #[DataProvider('moveCursorByRowsProvider')]
    public function testMoveCursorByRows(string $text, int $line, int $col, int $columns, array $moves)
    {
        $doc = new EditorDocument();
        $doc->setText($text);
        $doc->setCursorLine($line);
        $doc->setCursorCol($col);

        foreach ($moves as [$rows, $expectedLine, $expectedCol]) {
            $moved = [$expectedLine, $expectedCol] !== [$doc->getCursorLine(), $doc->getCursorCol()];
            $this->assertSame($moved, $doc->moveCursorByRows($rows, $columns));
            $this->assertSame([$expectedLine, $expectedCol], [$doc->getCursorLine(), $doc->getCursorCol()]);
        }
    }

    public static function moveCursorByRowsProvider(): iterable
    {
        // "aaa bbb ccc" wraps into "aaa ", "bbb " and "ccc" on 5 columns
        yield 'up from the end of a wrapped line' => ["x\naaa bbb ccc", 1, 11, 5, [[-1, 1, 7], [-1, 1, 3], [-1, 0, 1], [-1, 0, 1]]];
        yield 'down through a wrapped line' => ["xy\naaa bbb ccc\nz", 0, 1, 5, [[1, 1, 1], [1, 1, 5], [1, 1, 9], [1, 2, 1], [1, 2, 1]]];
        yield 'the end of a row belongs to the next one' => ["aaaaa\nbbbbbccc", 0, 5, 5, [[1, 1, 4], [1, 1, 8]]];
        yield 'several rows' => ["aaa bbb ccc\naaa bbb ccc", 0, 0, 5, [[4, 1, 4], [-3, 0, 4], [9, 1, 8], [-9, 0, 0]]];
        yield 'wide characters are two columns wide' => ["中文字\n0123456789", 0, 9, 20, [[1, 1, 6], [-1, 0, 9]]];
        yield 'accented letters are one column wide' => ["éééé\n0123456789", 0, 8, 20, [[1, 1, 4], [-1, 0, 8]]];
        yield 'wrapped wide characters' => ['中文字中文字', 0, 3, 6, [[1, 0, 12], [-1, 0, 3]]];
        yield 'the column is remembered over a shorter line' => ["0123456789\nab\n0123456789", 0, 8, 20, [[1, 1, 2], [1, 2, 8], [-1, 1, 2], [-1, 0, 8]]];
        yield 'the column is remembered over a shorter row' => ['aaaaaaaaa bb cccccccc dddddddddd', 0, 7, 10, [[1, 0, 12], [1, 0, 20], [1, 0, 29], [-3, 0, 7]]];
        yield 'empty line' => ["ab\n\nab", 0, 2, 20, [[1, 1, 0], [1, 2, 2]]];
    }

    public function testTheColumnIsMeasuredAgainAfterAResize()
    {
        $doc = new EditorDocument();
        $doc->setText(implode("\n", array_fill(0, 3, str_repeat('a', 80))));
        $doc->setCursorCol(60);
        $doc->moveCursorDown(80);
        $doc->moveCursorDown(40);

        $this->assertSame([2, 20], [$doc->getCursorLine(), $doc->getCursorCol()]);
    }

    #[DataProvider('forgetColumnProvider')]
    public function testTheColumnIsForgottenWhenTheCursorMovesOtherwise(\Closure $action, int $expectedCol)
    {
        $doc = new EditorDocument();
        $doc->setText("0123456789\nab\n0123456789\n0123456789");
        $doc->setCursorCol(8);
        $doc->moveCursorDown();

        $action($doc);
        $doc->moveCursorDown();

        $this->assertSame($expectedCol, $doc->getCursorCol());
    }

    public static function forgetColumnProvider(): iterable
    {
        yield 'left' => [static fn (EditorDocument $doc) => $doc->moveCursorLeft(), 1];
        yield 'right' => [static fn (EditorDocument $doc) => $doc->moveCursorRight(), 0];
        yield 'word left' => [static fn (EditorDocument $doc) => $doc->moveWordBackwards(), 0];
        yield 'word right' => [static fn (EditorDocument $doc) => $doc->moveWordForwards(), 0];
        yield 'jump to a character' => [static fn (EditorDocument $doc) => $doc->jumpToChar('a', 'backward'), 0];
        yield 'line start' => [static fn (EditorDocument $doc) => $doc->moveToLineStart(), 0];
        yield 'left and back' => [static function (EditorDocument $doc) {
            $doc->moveCursorLeft();
            $doc->moveCursorRight();
        }, 2];
        yield 'line end, already there' => [static fn (EditorDocument $doc) => $doc->moveToLineEnd(), 2];
        yield 'typing and back' => [static function (EditorDocument $doc) {
            $doc->insertText('c');
            $doc->deleteCharBackward();
        }, 2];
        yield 'undo' => [static function (EditorDocument $doc) {
            $doc->insertText('c');
            $doc->moveCursorUp();
            $doc->moveCursorDown();
            $doc->undo();
        }, 2];
        yield 'redo' => [static function (EditorDocument $doc) {
            $doc->insertText('c');
            $doc->undo();
            $doc->moveCursorUp();
            $doc->moveCursorDown();
            $doc->redo();
        }, 3];
        yield 'typing' => [static fn (EditorDocument $doc) => $doc->insertText('c'), 3];
        yield 'pasting' => [static fn (EditorDocument $doc) => $doc->handlePaste('c'), 3];
        yield 'new line' => [static fn (EditorDocument $doc) => $doc->insertNewLine(), 0];
        yield 'backspace' => [static fn (EditorDocument $doc) => $doc->deleteCharBackward(), 1];
        yield 'delete' => [static fn (EditorDocument $doc) => $doc->deleteCharForward(), 2];
        yield 'delete the line' => [static fn (EditorDocument $doc) => $doc->deleteLine(), 2];
        yield 'kill to the line start' => [static fn (EditorDocument $doc) => $doc->deleteToLineStart(), 0];
        yield 'kill a word backward' => [static fn (EditorDocument $doc) => $doc->deleteWordBackward(), 0];
        yield 'yank' => [static function (EditorDocument $doc) {
            $doc->getKillRing()->add('c', false);
            $doc->yank();
        }, 3];
        yield 'new text' => [static fn (EditorDocument $doc) => $doc->setText("ab\n0123456789"), 0];
        yield 'cursor set' => [static fn (EditorDocument $doc) => $doc->setCursorCol(2), 2];
        yield 'cursor line set' => [static fn (EditorDocument $doc) => $doc->setCursorLine(2), 2];
    }

    #[DataProvider('moveOverWrappedPasteMarkerProvider')]
    public function testMoveCursorByRowsGoesOverAWrappedPasteMarker(string $before, string $after, bool $fromEnd, int $rows, array $expected)
    {
        $doc = new EditorDocument();
        $doc->insertText($before);
        $doc->handlePaste(implode("\n", range(1, 12)));
        $marker = \strlen($doc->getPasteMarkers()[0]['marker']);
        $doc->insertText($after);
        if (!$fromEnd) {
            $doc->moveToLineStart();
        }

        $positions = [];
        while ($doc->moveCursorByRows($rows, 10)) {
            $positions[] = $doc->getCursorCol();
        }

        $this->assertSame(array_map(static fn (array $position) => $position[0] + $position[1] * $marker, $expected), $positions);
    }

    /**
     * The expected columns are an offset, and whether it counts from the end of the marker.
     */
    public static function moveOverWrappedPasteMarkerProvider(): iterable
    {
        yield 'down from its start' => ['', '', false, 1, [[0, 1]]];
        yield 'up from its end' => ['', '', true, -1, [[0, 0]]];
        yield 'down from the text before it' => ['ab ', '', false, 1, [[3, 1]]];
    }

    // --- Jump To Character ---

    #[DataProvider('jumpToCharProvider')]
    public function testJumpToChar(string $text, string $char, string $direction, int $expectedLine, int $expectedCol, bool $expectedResult)
    {
        $doc = new EditorDocument();
        $doc->setText($text);
        $doc->moveToLineStart();

        $result = $doc->jumpToChar($char, $direction);

        $this->assertSame($expectedResult, $result);
        if ($expectedResult) {
            $this->assertSame($expectedLine, $doc->getCursorLine());
            $this->assertSame($expectedCol, $doc->getCursorCol());
        }
    }

    /**
     * @return iterable<string, array{string, string, string, int, int, bool}>
     */
    public static function jumpToCharProvider(): iterable
    {
        yield 'forward to char' => ['Hello World', 'W', 'forward', 0, 6, true];
        yield 'forward skips current position' => ['aabaa', 'a', 'forward', 0, 1, true];
        yield 'forward across lines' => ["Hello\nWorld", 'W', 'forward', 1, 0, true];
        yield 'no match' => ['Hello', 'Z', 'forward', 0, 0, false];
    }

    // --- Undo/Redo ---

    public function testUndoRedo()
    {
        $doc = new EditorDocument();
        $doc->insertText('A');
        $doc->insertText('B');
        $doc->insertText('C');

        $this->assertSame('ABC', $doc->getText());

        $this->assertTrue($doc->undo());
        $this->assertSame('AB', $doc->getText());

        $this->assertTrue($doc->undo());
        $this->assertSame('A', $doc->getText());

        $this->assertTrue($doc->redo());
        $this->assertSame('AB', $doc->getText());

        $this->assertTrue($doc->redo());
        $this->assertSame('ABC', $doc->getText());

        $this->assertFalse($doc->redo());
    }

    public function testUndoOnEmptyStack()
    {
        $doc = new EditorDocument();

        $this->assertFalse($doc->undo());
    }

    public function testNewEditClearsRedoStack()
    {
        $doc = new EditorDocument();
        $doc->insertText('A');
        $doc->insertText('B');
        $doc->undo();
        $doc->insertText('C');

        $this->assertSame('AC', $doc->getText());
        $this->assertFalse($doc->redo());
    }

    public function testUndoStackIsBoundedByMemoryBudget()
    {
        $doc = new EditorDocument();
        $doc->setText(str_repeat('x', 5 * 1024 * 1024));

        for ($i = 0; $i < 20; ++$i) {
            $doc->insertText('y');
        }

        $stack = new \ReflectionProperty($doc, 'undoStack');
        $entries = $stack->getValue($doc);
        $this->assertLessThan(10, \count($entries), 'Undo stack should evict snapshots when memory budget is exceeded');
        $this->assertGreaterThan(0, \count($entries), 'At least one undo snapshot should remain');

        $this->assertTrue($doc->undo());
    }

    // --- Kill Ring ---

    public function testYankAndYankPop()
    {
        $doc = new EditorDocument();
        $doc->insertText('Hello World');

        // Delete to line end (from start)
        $doc->moveToLineStart();
        $doc->deleteToLineEnd();
        $this->assertSame('', $doc->getText());

        // Yank it back
        $this->assertTrue($doc->yank());
        $this->assertSame('Hello World', $doc->getText());
    }

    public function testYankWithEmptyKillRing()
    {
        $doc = new EditorDocument();

        $this->assertFalse($doc->yank());
    }

    public function testSetTextEndsTheCurrentKill()
    {
        $doc = new EditorDocument();
        $doc->insertText('one two');
        $doc->deleteWordBackward();

        $doc->setText('first');
        $doc->moveToLineEnd();
        $doc->deleteWordBackward();
        $doc->yank();

        $this->assertSame('first', $doc->getText());
    }

    public function testSetTextEndsTheCurrentYank()
    {
        $doc = new EditorDocument();
        $doc->insertText("first line\none two");
        $doc->deleteWordBackward();
        $doc->moveToLineStart();
        $doc->deleteToLineEnd();
        $doc->insertText('x');
        $doc->deleteToLineStart();
        $doc->yank();

        $doc->setText('abcdef');

        $this->assertFalse($doc->yankPop());
        $this->assertSame('abcdef', $doc->getText());
        $this->assertSame(0, $doc->getCursorLine());

        $this->assertTrue($doc->yank());
        $this->assertSame('xabcdef', $doc->getText());
    }

    public function testYankPopWithNoYank()
    {
        $doc = new EditorDocument();

        $this->assertFalse($doc->yankPop());
    }

    #[DataProvider('killAfterCursorMoveProvider')]
    public function testCursorMoveEndsTheCurrentKill(\Closure $moveAndKill, string $killed)
    {
        $doc = new EditorDocument();
        $doc->setText("aaa bbb\nccc ddd eee\nfff ggg");
        $doc->setCursorLine(1);
        $doc->setCursorCol(8);
        $doc->deleteWordBackward();

        $moveAndKill($doc);

        $this->assertSame($killed, $doc->getKillRing()->peek());
    }

    /**
     * @return iterable<string, array{\Closure(EditorDocument): void, string}>
     */
    public static function killAfterCursorMoveProvider(): iterable
    {
        yield 'left' => [static function (EditorDocument $doc) {
            $doc->moveCursorLeft();
            $doc->deleteToLineStart();
        }, 'ccc'];
        yield 'right' => [static function (EditorDocument $doc) {
            $doc->moveCursorRight();
            $doc->deleteToLineEnd();
        }, 'ee'];
        yield 'line start' => [static function (EditorDocument $doc) {
            $doc->moveToLineStart();
            $doc->deleteToLineEnd();
        }, 'ccc eee'];
        yield 'line end' => [static function (EditorDocument $doc) {
            $doc->moveToLineEnd();
            $doc->deleteToLineStart();
        }, 'ccc eee'];
        yield 'up' => [static function (EditorDocument $doc) {
            $doc->moveCursorUp();
            $doc->deleteToLineEnd();
        }, 'bbb'];
        yield 'down' => [static function (EditorDocument $doc) {
            $doc->moveCursorDown();
            $doc->deleteToLineEnd();
        }, 'ggg'];
        yield 'word left' => [static function (EditorDocument $doc) {
            $doc->moveWordBackwards();
            $doc->deleteToLineEnd();
        }, 'ccc eee'];
        yield 'word right' => [static function (EditorDocument $doc) {
            $doc->moveWordForwards();
            $doc->deleteToLineStart();
        }, 'ccc eee'];
    }

    public function testCursorMoveEndsTheCurrentYank()
    {
        $killRing = new KillRing();
        $killRing->add('one', false);
        $killRing->resetAction();
        $killRing->add('two', false);

        $doc = new EditorDocument($killRing);
        $doc->setText('ab');
        $doc->setCursorCol(1);
        $doc->yank();
        $doc->moveCursorLeft();

        $this->assertFalse($doc->yankPop());
        $this->assertSame('atwob', $doc->getText());
    }

    // --- Paste Handling ---

    public function testSmallPasteDoesNotCreateMarker()
    {
        $doc = new EditorDocument();
        $doc->handlePaste("line 1\nline 2\nline 3");

        $this->assertSame("line 1\nline 2\nline 3", $doc->getText());
        $this->assertSame([], $doc->getPasteMarkers());
    }

    public function testMultiLinePasteIsASingleUndoStep()
    {
        $doc = new EditorDocument();
        $doc->insertText('start');
        $doc->handlePaste("line 1\nline 2\nline 3");
        $this->assertSame("startline 1\nline 2\nline 3", $doc->getText());

        $this->assertTrue($doc->undo());
        $this->assertSame('start', $doc->getText());
        $this->assertSame(0, $doc->getCursorLine());
        $this->assertSame(5, $doc->getCursorCol());
    }

    public function testMultiLinePasteIsRedoneInOneStep()
    {
        $doc = new EditorDocument();
        $doc->handlePaste("line 1\nline 2\nline 3");
        $doc->undo();

        $this->assertTrue($doc->redo());
        $this->assertSame("line 1\nline 2\nline 3", $doc->getText());
    }

    public function testPasteInTheMiddleOfALine()
    {
        $doc = new EditorDocument();
        $doc->setText('ab');
        $doc->setCursorCol(1);
        $doc->handlePaste("X\nY");

        $this->assertSame("aX\nYb", $doc->getText());
        $this->assertSame(1, $doc->getCursorLine());
        $this->assertSame(1, $doc->getCursorCol());
    }

    public function testPasteInTheMiddleOfALaterLine()
    {
        $doc = new EditorDocument();
        $doc->setText("first\nab\nlast");
        $doc->moveCursorDown();
        $doc->setCursorCol(1);
        $doc->handlePaste("X\nY\nZ");

        $this->assertSame("first\naX\nY\nZb\nlast", $doc->getText());
        $this->assertSame(3, $doc->getCursorLine());
        $this->assertSame(1, $doc->getCursorCol());
    }

    public function testPasteStripsControlBytesToPreventTerminalInjection()
    {
        $doc = new EditorDocument();
        // Simulated hostile clipboard content: tries to set terminal title
        // (OSC 0), inject color (CSI), and emit BEL/DEL. The introducer ESC
        // (\x1b), BEL (\x07) and DEL (\x7f) are stripped so the terminal
        // can't interpret the sequences; remaining payload bytes appear as
        // visible literal text. TAB and LF must be preserved.
        $doc->handlePaste("hello\x1b]0;evil\x07\x1b[31mred\x1b[0m\tworld\x7f\nline2");

        $this->assertSame("hello]0;evil[31mred[0m\tworld\nline2", $doc->getText());
    }

    public function testPasteStripsUtf8EncodedC1Controls()
    {
        $doc = new EditorDocument();
        // U+009B (CSI in C1) encoded as UTF-8 is 0xc2 0x9b. Followed by [31m
        // it would be a CSI sequence on terminals that honour 8-bit C1.
        $doc->handlePaste("hello\xc2\x9b[31mworld");

        $this->assertSame('hello[31mworld', $doc->getText());
    }

    public function testLargePasteCreatesMarker()
    {
        $doc = new EditorDocument();
        $content = implode("\n", array_map(static fn ($i) => "line $i", range(1, 15)));
        $doc->handlePaste($content);

        $markers = $doc->getPasteMarkers();
        $this->assertCount(1, $markers);
        $this->assertSame($content, $markers[0]['content']);

        // getText() expands the marker
        $this->assertSame($content, $doc->getText());
    }

    public function testSetTextClearsPasteMarkers()
    {
        $doc = new EditorDocument();
        $content = implode("\n", array_map(static fn ($i) => "line $i", range(1, 15)));
        $doc->handlePaste($content);
        $this->assertNotSame([], $doc->getPasteMarkers());

        $doc->setText('new');
        $this->assertSame([], $doc->getPasteMarkers());
    }

    #[DataProvider('killPasteMarkerProvider')]
    public function testKilledPasteMarkerIsYankedAsThePastedContentAfterSetText(\Closure $kill)
    {
        $content = implode("\n", array_map(static fn ($i) => "line $i", range(1, 12)));
        $doc = new EditorDocument();
        $doc->handlePaste($content);

        $kill($doc);
        $doc->setText('');
        $doc->yank();

        $this->assertSame($content, $doc->getText());
    }

    /**
     * @return iterable<string, array{\Closure(EditorDocument): void}>
     */
    public static function killPasteMarkerProvider(): iterable
    {
        yield 'to line start' => [static function (EditorDocument $doc) {
            $doc->deleteToLineStart();
        }];
        yield 'to line end' => [static function (EditorDocument $doc) {
            $doc->moveToLineStart();
            $doc->deleteToLineEnd();
        }];
        yield 'word backward' => [static function (EditorDocument $doc) {
            $doc->deleteWordBackward();
        }];
        yield 'word forward' => [static function (EditorDocument $doc) {
            $doc->moveToLineStart();
            $doc->deleteWordForward();
        }];
    }

    public function testKilledPasteMarkerIsYankedAsThePastedContentInADocumentThatSharesTheKillRing()
    {
        $content = implode("\n", array_map(static fn ($i) => "line $i", range(1, 12)));
        $killRing = new KillRing();
        $doc = new EditorDocument($killRing);
        $doc->handlePaste($content);
        $doc->deleteToLineStart();

        $other = new EditorDocument($killRing);
        $other->yank();

        $this->assertSame($content, $other->getText());
    }

    public function testKilledTextAroundAPasteMarkerIsYankedWithThePastedContent()
    {
        $content = implode("\n", array_map(static fn ($i) => "line $i", range(1, 12)));
        $doc = new EditorDocument();
        $doc->insertText('keep a ');
        $doc->handlePaste($content);
        $doc->insertText(' b');
        $doc->setCursorCol(5);

        $doc->deleteToLineEnd();
        $this->assertSame('keep ', $doc->getText());

        $doc->setText('');
        $doc->yank();

        $this->assertSame('a '.$content.' b', $doc->getText());
    }

    public function testYankPopOfAKilledPasteMarkerInsertsThePastedContent()
    {
        $content = implode("\n", array_map(static fn ($i) => "line $i", range(1, 12)));
        $doc = new EditorDocument();
        $doc->handlePaste($content);
        $doc->deleteToLineStart();
        $doc->insertText('x');
        $doc->deleteToLineStart();

        $doc->setText('');
        $doc->yank();
        $this->assertSame('x', $doc->getText());

        $this->assertTrue($doc->yankPop());
        $this->assertSame($content, $doc->getText());
    }

    public function testUndoOfAKilledPasteMarkerRestoresTheMarker()
    {
        $content = implode("\n", array_map(static fn ($i) => "line $i", range(1, 12)));
        $doc = new EditorDocument();
        $doc->handlePaste($content);
        $marker = $doc->getPasteMarkers()[0]['marker'];
        $doc->deleteToLineStart();

        $this->assertTrue($doc->undo());
        $this->assertSame([$marker], $doc->getLines());
        $this->assertSame($content, $doc->getText());

        $this->assertTrue($doc->redo());
        $this->assertSame([''], $doc->getLines());

        $doc->yank();
        $this->assertSame(explode("\n", $content), $doc->getLines());
    }

    // --- UTF-8 ---

    #[DataProvider('utf8DeletionProvider')]
    public function testUtf8BackwardDeletion(string $input, string $expected)
    {
        $doc = new EditorDocument();
        $doc->setText($input);
        $doc->moveToLineEnd();
        $doc->deleteCharBackward();

        $this->assertSame($expected, $doc->getText());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function utf8DeletionProvider(): iterable
    {
        yield 'Latin accent' => ['café', 'caf'];
        yield 'Emoji' => ['hello👋', 'hello'];
        yield 'Japanese' => ['日本', '日'];
        yield 'CJK' => ['中文', '中'];
    }

    /**
     * The cursor is a byte offset into one line. Carrying it to another line
     * clamps it to that line's length, and a length is not a character
     * boundary.
     */
    public function testMovingDownOntoAShorterLineOfWideCharactersKeepsTheDocumentValid()
    {
        $doc = new EditorDocument();
        $doc->setText("abcde\n日本");
        $doc->setCursorLine(0);
        $doc->setCursorCol(3);

        $doc->moveCursorDown();
        $this->assertSame(3, $doc->getCursorCol(), 'The cursor sits between the two characters, not inside the second.');

        $doc->insertText('x');
        $this->assertSame("abcde\n日x本", $doc->getText());
        $this->assertTrue(mb_check_encoding($doc->getText(), 'UTF-8'));
    }

    public function testMovingUpOntoALineOfWideCharactersKeepsTheDocumentValid()
    {
        $doc = new EditorDocument();
        $doc->setText("日本\nabcde");
        $doc->setCursorLine(1);
        $doc->setCursorCol(3);

        $doc->moveCursorUp();
        $this->assertSame(3, $doc->getCursorCol());

        $doc->insertText('x');
        $this->assertTrue(mb_check_encoding($doc->getText(), 'UTF-8'));
    }

    public function testSetCursorColLandsOnACharacterBoundary()
    {
        $doc = new EditorDocument();
        $doc->setText('日本語');

        foreach ([0 => 0, 1 => 0, 2 => 0, 3 => 3, 4 => 3, 5 => 3, 6 => 6, 99 => 9] as $asked => $expected) {
            $doc->setCursorCol($asked);
            $this->assertSame($expected, $doc->getCursorCol(), \sprintf('Column %d snaps to %d.', $asked, $expected));
        }
    }

    public function testDeletingALineLandsTheCursorOnACharacterBoundary()
    {
        $doc = new EditorDocument();
        $doc->setText("abcde\n日本\nlast");
        $doc->setCursorLine(0);
        $doc->setCursorCol(4);

        $doc->deleteLine();

        $this->assertSame(3, $doc->getCursorCol());
    }
}
