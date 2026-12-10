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
        $result = $viewport->computeViewport($lines, 20, 10, 80, false, 1);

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
        $viewport->computeViewport($lines, 20, 10, 80, false, 1);

        // Now cursor goes back to line 0
        $result = $viewport->computeViewport($lines, 0, 10, 80, false, 1);

        $this->assertSame(0, $result['scroll_offset']);
    }

    public function testVisibleLinesAreCountedFromTheNewScrollOffset()
    {
        $viewport = new EditorViewport();
        $lines = [str_repeat('a', 25), 'b', 'c', 'd', 'e', 'f'];

        $this->assertSame(['scroll_offset' => 2, 'visible_line_count' => 3, 'lines_above' => 2, 'lines_below' => 1], $viewport->computeViewport($lines, 4, 3, 10, false, 1));
        $this->assertSame(['scroll_offset' => 0, 'visible_line_count' => 1, 'lines_above' => 0, 'lines_below' => 5], $viewport->computeViewport($lines, 0, 3, 10, false, 1));
    }

    public function testTheMinimumLinesAreShownPastTheContentAsFarAsThereIsRoom()
    {
        $this->assertSame(4, (new EditorViewport())->computeViewport([''], 0, 7, 80, false, 4)['visible_line_count']);
        $this->assertSame(3, (new EditorViewport())->computeViewport([''], 0, 3, 80, false, 4)['visible_line_count']);
        $this->assertSame(5, (new EditorViewport())->computeViewport(['a', 'b', 'c', 'd', 'e'], 0, 7, 80, false, 4)['visible_line_count']);
        // A line that wraps to 3 rows leaves room for 1 empty row only
        $this->assertSame(2, (new EditorViewport())->computeViewport([str_repeat('a', 25)], 0, 7, 10, false, 4)['visible_line_count']);
        // Not while lines are cut off below: they are counted as such
        $viewport = (new EditorViewport())->computeViewport([str_repeat('a', 75), str_repeat('a', 75)], 0, 10, 10, false, 5);
        $this->assertSame(1, $viewport['visible_line_count']);
        $this->assertSame(1, $viewport['lines_below']);
    }

    public function testComputeViewportExpandedMode()
    {
        $viewport = new EditorViewport();
        $lines = ['Line 1', 'Line 2'];

        $result = $viewport->computeViewport($lines, 0, 20, 80, true, 1);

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

        $result = $viewport->computeViewport($lines, 15, 10, 80, false, 1);

        $this->assertGreaterThan(0, $result['lines_above']);
        $this->assertGreaterThan(0, $result['lines_below']);
    }

    public function testPageScrollDown()
    {
        $viewport = new EditorViewport();
        $lines = [];
        for ($i = 0; $i < 50; ++$i) {
            $lines[] = "Line $i";
        }

        $result = $viewport->pageScroll($lines, 1, 10, 0, 0);

        $this->assertNotNull($result);
        $this->assertSame(10, $result['cursor_line']);
    }

    public function testPageScrollUp()
    {
        $viewport = new EditorViewport();
        $lines = [];
        for ($i = 0; $i < 50; ++$i) {
            $lines[] = "Line $i";
        }

        $result = $viewport->pageScroll($lines, -1, 10, 20, 0);

        $this->assertNotNull($result);
        $this->assertSame(10, $result['cursor_line']);
    }

    public function testPageScrollClampsToEnd()
    {
        $viewport = new EditorViewport();
        $lines = ['A', 'B', 'C'];

        $result = $viewport->pageScroll($lines, 1, 100, 0, 0);

        $this->assertNotNull($result);
        $this->assertSame(2, $result['cursor_line']);
    }

    public function testPageScrollReturnsNullWhenNoChange()
    {
        $viewport = new EditorViewport();
        $lines = ['A'];

        $result = $viewport->pageScroll($lines, 1, 10, 0, 0);

        $this->assertNull($result);
    }

    public function testReset()
    {
        $viewport = new EditorViewport();

        // Scroll via pageScroll to change offset, then reset
        $lines = [];
        for ($i = 0; $i < 20; ++$i) {
            $lines[] = "Line $i";
        }

        // computeViewport with cursor at line 15 will adjust scrollOffset
        $viewport->computeViewport($lines, 15, 5, 80, false, 0);
        $this->assertGreaterThan(0, $viewport->getScrollOffset());

        $viewport->reset();
        $this->assertSame(0, $viewport->getScrollOffset());
    }
}
