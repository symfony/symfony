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
use Symfony\Component\Tui\Widget\Editor\EditorViewport;

class EditorViewportTest extends TestCase
{
    public function testComputeViewportKeepsCursorVisible()
    {
        $viewport = new EditorViewport();
        $lines = [];
        for ($i = 0; $i < 50; ++$i) {
            $lines[] = "Line $i";
        }

        // Cursor at line 20, viewport shows 10 rows
        $result = $viewport->computeViewport($lines, 20, 0, 10, 80, false, 1);

        $this->assertGreaterThanOrEqual($result['scroll_offset'], 20);
        $this->assertLessThan($result['scroll_offset'] + $result['visible_line_count'], 20);
    }

    public function testComputeViewportScrollsUpWhenCursorAbove()
    {
        $viewport = new EditorViewport();
        $lines = [];
        for ($i = 0; $i < 50; ++$i) {
            $lines[] = "Line $i";
        }

        // First, scroll to line 20
        $viewport->computeViewport($lines, 20, 0, 10, 80, false, 1);

        // Now cursor goes back to line 0
        $result = $viewport->computeViewport($lines, 0, 0, 10, 80, false, 1);

        $this->assertSame(0, $result['scroll_offset']);
    }

    public function testVisibleLinesAreCountedFromTheNewScrollOffset()
    {
        $viewport = new EditorViewport();
        $lines = [str_repeat('a', 25), 'b', 'c', 'd', 'e', 'f'];

        $this->assertSame(['scroll_offset' => 2, 'scroll_row' => 0, 'visible_line_count' => 3, 'lines_above' => 2, 'lines_below' => 1], $viewport->computeViewport($lines, 4, 0, 3, 10, false, 1));
        $this->assertSame(['scroll_offset' => 0, 'scroll_row' => 0, 'visible_line_count' => 1, 'lines_above' => 0, 'lines_below' => 5], $viewport->computeViewport($lines, 0, 0, 3, 10, false, 1));
    }

    public function testTheMinimumLinesAreShownPastTheContentAsFarAsThereIsRoom()
    {
        $this->assertSame(4, (new EditorViewport())->computeViewport([''], 0, 0, 7, 80, false, 4)['visible_line_count']);
        $this->assertSame(3, (new EditorViewport())->computeViewport([''], 0, 0, 3, 80, false, 4)['visible_line_count']);
        $this->assertSame(5, (new EditorViewport())->computeViewport(['a', 'b', 'c', 'd', 'e'], 0, 0, 7, 80, false, 4)['visible_line_count']);
        // A line that wraps to 3 rows leaves room for 1 empty row only
        $this->assertSame(2, (new EditorViewport())->computeViewport([str_repeat('a', 25)], 0, 0, 7, 10, false, 4)['visible_line_count']);
        // Not while rows are cut off below: their lines are counted as such
        $viewport = (new EditorViewport())->computeViewport([str_repeat('a', 75), str_repeat('a', 75)], 0, 0, 10, 10, false, 5);
        $this->assertSame(2, $viewport['visible_line_count']);
        $this->assertSame(1, $viewport['lines_below']);
    }

    public function testComputeViewportExpandedMode()
    {
        $viewport = new EditorViewport();
        $lines = ['Line 1', 'Line 2'];

        $result = $viewport->computeViewport($lines, 0, 0, 20, 80, true, 1);

        // In expanded mode, visibleLineCount should fill available space
        $this->assertSame(2, $result['visible_line_count']);
    }

    public function testComputeViewportReportsLinesAboveAndBelow()
    {
        $viewport = new EditorViewport();
        $lines = [];
        for ($i = 0; $i < 30; ++$i) {
            $lines[] = "Line $i";
        }

        $result = $viewport->computeViewport($lines, 15, 0, 10, 80, false, 1);

        $this->assertGreaterThan(0, $result['lines_above']);
        $this->assertGreaterThan(0, $result['lines_below']);
    }

    /**
     * @param array{int, int, int, int, int} $expected
     */
    #[DataProvider('scrollByRowsProvider')]
    public function testScrollsByRows(array $cursors, array $expected)
    {
        $viewport = new EditorViewport();
        // 3, 1 and 4 rows
        $lines = [str_repeat('a', 25), 'b', str_repeat('c', 35)];

        foreach ($cursors as [$line, $col]) {
            $result = $viewport->computeViewport($lines, $line, $col, 3, 10, false, 1);
        }

        $this->assertSame($expected, array_values($result));
    }

    /**
     * @return iterable<string, array{list<array{int, int}>, array{int, int, int, int, int}}>
     */
    public static function scrollByRowsProvider(): iterable
    {
        yield 'no scroll' => [[[0, 25]], [0, 0, 1, 0, 2]];
        yield 'the first line is cut' => [[[1, 0]], [0, 1, 2, 1, 1]];
        yield 'both ends are cut' => [[[2, 0]], [0, 2, 3, 1, 1]];
        yield 'inside a line with more rows than the editor' => [[[2, 25]], [2, 0, 1, 2, 1]];
        yield 'end' => [[[2, 35]], [2, 1, 1, 3, 0]];
        yield 'back up by one row' => [[[2, 35], [2, 5]], [2, 0, 1, 2, 1]];
        yield 'no scroll while the cursor is visible' => [[[2, 35], [2, 15]], [2, 1, 1, 3, 0]];
    }

    public function testTheScrollFollowsANewWidth()
    {
        $viewport = new EditorViewport();
        $viewport->computeViewport([str_repeat('a', 50)], 0, 50, 2, 10, false, 1);

        $this->assertSame([0, 0, 1, 0, 0], array_values($viewport->computeViewport([str_repeat('a', 50)], 0, 50, 2, 80, false, 1)));
    }

    public function testScrollsBackUpWhenTheTextGetsShorter()
    {
        $viewport = new EditorViewport();
        $viewport->computeViewport([str_repeat('a', 100)], 0, 100, 7, 10, false, 1);
        $this->assertSame([0, 0, 1, 0, 0], array_values($viewport->computeViewport([str_repeat('a', 65)], 0, 65, 7, 10, false, 1)));

        $viewport->computeViewport(['a', 'b', 'c', 'd', 'e'], 4, 0, 3, 10, false, 1);
        $this->assertSame([1, 0, 3, 1, 0], array_values($viewport->computeViewport(['a', 'b', 'c', 'd'], 3, 0, 3, 10, false, 1)));
    }

    public function testReset()
    {
        $viewport = new EditorViewport();

        $lines = [];
        for ($i = 0; $i < 20; ++$i) {
            $lines[] = "Line $i";
        }

        // computeViewport with cursor at line 15 will adjust scrollOffset
        $viewport->computeViewport($lines, 15, 0, 5, 80, false, 0);
        $this->assertGreaterThan(0, $viewport->getScrollOffset());

        $viewport->reset();
        $this->assertSame(0, $viewport->getScrollOffset());
    }
}
