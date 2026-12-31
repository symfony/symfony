<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Align;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\Tui\Widget\VerticallyExpandableInterface;

class ScrollbackSkipTest extends TestCase
{
    private const array SCREEN_4 = [['A0', 'B0', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3'], ['B3', '', 'L1', 'L2']];
    private const array SCREEN_6 = [['A0', 'B0', '', 'A1', 'B1', '', 'A2', 'B2'], ['', 'A3', 'B3', '', 'L1', 'L2']];

    public function testRowsInTheScrollbackAreNotVisitedAgain()
    {
        [$tui, $screen, , $committed, $tail] = $this->createLongList(4);
        $this->assertSame(self::SCREEN_4, $this->screens($screen));
        $this->assertSame([2, 2, 2, 2], array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed));

        $tail->setText("L1\nL2 changed");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([2, 2, 2], \array_slice(array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed), 0, 3));
        $this->assertSame([1, 1, 1, 1], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));
        $this->assertSame([4, 2], [$tail->visits, $tail->renders]);
        $this->assertSame([self::SCREEN_4[0], ['B3', '', 'L1', 'L2 changed']], $this->screens($screen));
    }

    public function testAReplayWithoutChangesVisitsNoRow()
    {
        [$tui, $screen, , $committed, $tail] = $this->createLongList(4);
        $this->forgetVisits([...$committed, $tail]);

        $tui->requestRender(true);
        $tui->processRender();

        $this->assertSame([[0, 0], [0, 0], [0, 0], [0, 0], [0, 0]], array_map(static fn (CountingTextWidget $widget): array => [$widget->visits, $widget->renders], [...$committed, $tail]));
        $this->assertSame(self::SCREEN_4, $this->screens($screen));
    }

    public function testAChangedRowInTheScrollbackIsRenderedAgain()
    {
        [$tui, $screen, , $committed] = $this->createLongList(4);
        $this->forgetVisits($committed);

        $committed[1]->setText("A1 changed\nB1 changed");
        $tui->requestRender(true);
        $tui->processRender();

        $this->assertSame([0, 1, 0, 0], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));
        $this->assertSame([['A0', 'B0', '', 'A1 changed', 'B1 changed', '', 'A2', 'B2', '', 'A3'], ['B3', '', 'L1', 'L2']], $this->screens($screen));
    }

    public function testRowInvalidatedWhileRenderingIsDrawnAgain()
    {
        [$tui, $screen, $list, $committed] = $this->createLongList(4);
        $list->add(new class('loading') extends TextWidget {
            public function render(RenderContext $context): array
            {
                $lines = parent::render($context);
                $this->setText('loaded');

                return $lines;
            }
        });
        $tui->requestRender();
        $tui->processRender();
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame(2, $committed[0]->visits);
        $this->assertSame('loaded', $this->screens($screen)[1][3]);
    }

    public function testRowChangedWhileDetachedIsNotSkipped()
    {
        [$tui, $screen, $list, $committed, $tail] = $this->createLongList(4);
        $tui->remove($list);
        $tui->add($wrapper = (new ContainerWidget())->add($list));
        $tui->requestRender(true);
        $tui->processRender();
        $tail->setText("L1\nchanged");
        $tui->requestRender();
        $tui->processRender();

        $tui->remove($wrapper);
        $committed[0]->setText("changed\nB0");
        $tui->add($wrapper);
        $tui->requestRender();
        $tui->processRender();
        $tui->requestRender(true);
        $tui->processRender();

        $this->assertSame('changed', $this->screens($screen)[0][0]);
    }

    public function testStyleSheetAddedAfterSkippingRowsIsApplied()
    {
        [$tui, $screen, , , $tail] = $this->createLongList(4);
        $tail->setText("L1\nchanged");
        $tui->requestRender();
        $tui->processRender();

        $tui->addStyleSheet(new StyleSheet([CountingTextWidget::class => Style::padding([0, 1])]));
        $tui->processRender();
        $tui->requestRender(true);
        $tui->processRender();

        $this->assertSame(' A0', $this->screens($screen)[0][0]);
    }

    public function testRowsStayRightWhenARowAboveTheListComesAndGoes()
    {
        [$tui, $screen, $list, $committed] = $this->createLongList(6);
        $this->assertSame(self::SCREEN_6, $this->screens($screen));

        $tui->remove($list);
        $tui->add($popup = (new TextWidget('popup'))->transient());
        $tui->add($list);
        $tui->requestRender(true);
        $tui->processRender();
        $this->assertSame([['popup', ...self::SCREEN_6[0]], self::SCREEN_6[1]], $this->screens($screen));
        $this->assertSame([1, 1, 1, 1], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));

        $tui->remove($popup);
        $tui->requestRender(true);
        $tui->processRender();
        $this->assertSame(self::SCREEN_6, $this->screens($screen));

        $list->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([[...self::SCREEN_6[0], '', 'A3'], ['B3', '', 'L1', 'L2', '', 'footer']], $this->screens($screen));
        $this->assertSame([1, 1, 1, 1], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));
    }

    public function testRowsSkippedBeforeAFullRenderAreNotReusedAfterwards()
    {
        [$tui, $screen, , $committed, $tail] = $this->createLongList(4);
        $this->forgetVisits([...$committed, $tail]);
        $tail->setText("L1\nL2 changed");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([0, 0, 0], \array_slice(array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed), 0, 3));

        $committed[0]->setText("A0 changed\nB0 changed\nC0 changed");
        $tui->requestRender(true);
        $tui->processRender();
        $this->assertSame([['A0 changed', 'B0 changed', 'C0 changed', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3'], ['B3', '', 'L1', 'L2 changed']], $this->screens($screen));
        $this->forgetVisits([...$committed, $tail]);

        $tail->setText("L1\nL2 changed again");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A0 changed', 'B0 changed', 'C0 changed', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3'], ['B3', '', 'L1', 'L2 changed again']], $this->screens($screen));
        $this->assertSame([0, 0, 0, 0], array_map(static fn (CountingTextWidget $widget): int => $widget->renders, $committed));
        $this->assertSame([0, 0, 0, 2], array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed));
    }

    public function testAContainerRenderedWithoutPlacementIsWalkedWithIt()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $list = new ContainerWidget();
        $list->setStyle((new Style())->withDirection(Direction::Vertical)->withGap(1));
        $list->add((new CountingTextWidget("A0\nB0"))->finalize());
        $nested = new ContainerWidget();
        $nested->setStyle((new Style())->withDirection(Direction::Vertical));
        $nested->add($y = new CountingTextWidget('Y0'));
        $nested->add((new CountingTextWidget("X0\nX1"))->finalize());
        $list->add($nested);
        $list->add(new CountingTextWidget("L1\nL2\nL3"));
        $tui->add($list);
        $tui->requestRender();
        $tui->processRender();
        $expected = [['A0', 'B0', '', 'Y0', 'X0', 'X1'], ['', 'L1', 'L2', 'L3']];
        $this->assertSame($expected, $this->screens($screen));

        $y->transient();
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame($expected, $this->screens($screen));
    }

    public function testAChildThatTakesNoRowStillCountsForTheGapBeforeAFillingChild()
    {
        [$tui, $screen] = $this->createScreenTui(8);
        $list = new ContainerWidget();
        $list->setStyle((new Style())->withDirection(Direction::Vertical)->withGap(1));
        $list->add((new CountingTextWidget('A'))->finalize());
        $list->add(new EmptyWidget());
        $filling = new ContainerWidget();
        $filling->setStyle((new Style())->withDirection(Direction::Vertical));
        $filling->add(new CountingTextWidget('F'));
        $filling->expandVertically(true);
        $list->add($filling);
        $list->add($big = new CountingTextWidget("M1\nM2\nM3\nM4\nM5\nM6\nM7\nM8"));
        $list->add(new CountingTextWidget('T'));
        $tui->add($list);
        $tui->add(new CountingTextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();

        $big->setStyle((new Style())->withHidden());
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A'], ['', 'F', '', '', 'T', '', 'footer', '']], $this->screens($screen));
    }

    public function testASkippedWidgetDoesNotRunItsBeforeRenderHook()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $list = new ContainerWidget();
        $list->add($hook = (new CountingTextWidget("A\nB"))->finalize());
        $list->add((new TextWidget("C\nD\nE\nF"))->finalize());
        $list->add(new TextWidget('tail'));
        $tui->add($list);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A', 'B', 'C'], ['D', 'E', 'F', 'tail']], $this->screens($screen));
        $this->assertSame([1, 2], [$hook->renders, $hook->visits]);

        $list->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A', 'B', 'C', 'D'], ['E', 'F', 'tail', 'footer']], $this->screens($screen));
        $this->assertSame([1, 2], [$hook->renders, $hook->visits]);
    }

    public function testRowsSkippedStaySkippedWhenAChildIsAdded()
    {
        [$tui, $screen, $list, $committed, $tail] = $this->createLongList(4);
        $this->assertSame(self::SCREEN_4, $this->screens($screen));

        $tail->setText("L1\nL2 changed");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([2, 2, 2], \array_slice(array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed), 0, 3));
        $this->forgetVisits($committed);

        $list->add(new TextWidget('new'));
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([0, 0, 0, 2], array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed));
        $this->assertSame([['A0', 'B0', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3', 'B3'], ['L1', 'L2 changed', '', 'new']], $this->screens($screen));

        $this->forgetVisits($committed);
        $tail->setText("L1\nL2 changed again");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([0, 0, 0, 0], array_map(static fn (CountingTextWidget $widget): int => $widget->visits, $committed));
        $this->assertSame([['A0', 'B0', '', 'A1', 'B1', '', 'A2', 'B2', '', 'A3', 'B3'], ['L1', 'L2 changed again', '', 'new']], $this->screens($screen));
    }

    public function testRowsAreNotLostWhenAHookChangesTheChildrenWhileTheyAreLaidOut()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add($hidden = (new TextWidget('hidden'))->setStyle((new Style())->withHidden()));
        $tui->add((new TextWidget('A'))->finalize());
        $tui->add((new TextWidget('B'))->finalize());
        $tui->add($live = new HookedTextWidget("L1\nL2\nL3"));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A'], ['B', 'L1', 'L2', 'L3']], $this->screens($screen));

        $live->hook = static function (TextWidget $widget) use ($tui, $hidden): void {
            $tui->remove($hidden);
            $widget->setText("L1\nL2\nL3\nL4");
        };
        $live->setText("L1\nL2\nL3 changed");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', 'B'], ['L1', 'L2', 'L3', 'L4']], $this->screens($screen));
    }

    public function testRowsSkippedStayCommittedWhenAHookChangesTheChildrenWhileTheyAreLaidOut()
    {
        $renderer = new Renderer(null, null, true);
        $root = new ContainerWidget();
        for ($i = 0; $i < 5; ++$i) {
            $root->add((new TextWidget("h$i"))->finalize());
        }
        $root->add($live = new HookedTextWidget('live-0'));
        $root->add((new TextWidget('hidden'))->setStyle((new Style())->withHidden()));
        $renderer->renderFrame($root, 40, 8, 5);
        $live->setText('live-0 v1');
        $renderer->renderFrame($root, 40, 8, 5);

        $live->hook = static function () use ($root): void {
            $root->remove($root->all()[6]);
            $root->add((new TextWidget('hidden too'))->setStyle((new Style())->withHidden()));
        };
        $live->setText('live-0 v2');
        $frame = $renderer->renderFrame($root, 40, 8, 5);

        $this->assertSame(['h0', 'h1', 'h2', 'h3', 'h4', 'live-0 v2'], array_map('trim', \array_slice($frame->toArray(), 0, 6)));
        $this->assertSame(5, $renderer->getCommittedLineCount());
    }

    public function testASkippedChildAHookRemovesLosesItsCommittedCountForThatFrame()
    {
        $renderer = new Renderer(null, null, true);
        $root = new ContainerWidget();
        $root->add((new TextWidget('A'))->finalize());
        $root->add($b = (new TextWidget('B'))->finalize());
        $root->add($live = new HookedTextWidget("L1\nL2\nL3\nL4"));
        $renderer->renderFrame($root, 40, 4);
        $live->setText("L1\nL2\nL3\nL4 warm");
        $renderer->renderFrame($root, 40, 4, 2);

        $live->hook = static function () use ($root, $b): void {
            $root->remove($b);
        };
        $live->setText("L1\nL2\nL3\nL4 changed");
        $frame = $renderer->renderFrame($root, 40, 4, 2);

        $this->assertSame(['A', 'B', 'L1', 'L2', 'L3', 'L4 changed'], array_map('trim', $frame->toArray()));
        $this->assertSame(1, $renderer->getCommittedLineCount());
    }

    public function testAChildAHookAddsDuringTheLayoutIsShownWhenTheListRendersAgain()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add((new TextWidget('A'))->finalize());
        $tui->add((new TextWidget('B'))->finalize());
        $tui->add($live = new HookedTextWidget("L1\nL2"));
        $tui->add((new TextWidget('footer'))->finalize());
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A'], ['B', 'L1', 'L2', 'footer']], $this->screens($screen));

        $live->hook = static function () use ($tui): void {
            $tui->add((new TextWidget('N'))->finalize());
        };
        $live->setText("L1\nL2 changed");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A'], ['B', 'L1', 'L2 changed', 'footer']], $this->screens($screen));

        $live->setText("L1\nL2 changed again");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', 'B'], ['L1', 'L2 changed again', 'footer', 'N']], $this->screens($screen));
    }

    public function testAChildKeepsItsRowsWhenAHookReplacesAnotherAndTheCountStays()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add($hidden = (new TextWidget('hidden'))->setStyle((new Style())->withHidden()));
        $tui->add((new TextWidget('A'))->finalize());
        $tui->add((new TextWidget('B'))->finalize());
        $tui->add($live = new HookedTextWidget("L1\nL2\nL3"));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A'], ['B', 'L1', 'L2', 'L3']], $this->screens($screen));

        $live->hook = static function (TextWidget $widget) use ($tui, $hidden): void {
            $tui->remove($hidden);
            $tui->add((new TextWidget('hidden too'))->setStyle((new Style())->withHidden()));
            $widget->setText("L1\nL2\nL3\nL4");
        };
        $live->setText("L1\nL2\nL3 changed");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', 'B'], ['L1', 'L2', 'L3', 'L4']], $this->screens($screen));
    }

    public function testLiveChildThatBecomesEmptyLosesItsRectangleAfterMeasurement()
    {
        $renderer = new Renderer(null, null, true);
        $root = new ContainerWidget();
        $root->add($list = new ContainerWidget());
        $list->add((new TextWidget('A'))->finalize());
        $list->add($status = new TextWidget('B'));
        $list->add($tail = new TextWidget("C\nD\nE\nF"));
        $renderer->renderFrame($root, 40, 4);
        $this->assertSame(1, $renderer->getWidgetRect($status)?->row);

        $status->setText('');
        $frame = $renderer->renderFrame($root, 40, 4, 1);

        $this->assertSame(['A', 'C', 'D', 'E', 'F'], $frame->toArray());
        $this->assertSame(1, $renderer->getWidgetRect($tail)?->row);
        $this->assertNull($renderer->getWidgetRect($status));
    }

    public function testAnEmptyLiveChildCanBecomeVisibleWhenTheTailChanges()
    {
        $renderer = new Renderer(null, null, true);
        $root = new ContainerWidget();
        $root->add((new TextWidget('A'))->finalize());
        $root->add($status = new HookedTextWidget(''));
        $root->add($tail = new TextWidget("B\nC\nD\nE"));
        $renderer->renderFrame($root, 40, 4);

        $status->hook = static function (TextWidget $widget): void {
            $widget->setText('ready');
        };
        $tail->setText("C\nD\nE");
        $frame = $renderer->renderFrame($root, 40, 4, 1);

        $this->assertSame(['A', 'ready', 'C', 'D', 'E'], $frame->toArray());
    }

    #[DataProvider('provideAlignedListCases')]
    public function testAlignmentOfANestedListAndAfterACachedFrameIsAppliedOnce(bool $nested, bool $cachedFrame)
    {
        $renderer = new Renderer(null, null, true);
        $root = (new ContainerWidget())->setStyle((new Style())->withAlign(Align::Right));
        $list = new ContainerWidget();
        $root->add($nested ? (new ContainerWidget())->add($list) : $list);
        $list->add($head = (new TextWidget('A'))->finalize());
        $list->add($tail = new TextWidget("B\nC\nD\nE"));
        $renderer->renderFrame($root, 40, 4);
        $this->assertSame(39, $renderer->getWidgetRect($head)?->col);

        if ($cachedFrame) {
            $renderer->renderFrame($root, 40, 4, 1);
        }
        $tail->setText("B\nC\nD\nF");
        $frame = $renderer->renderFrame($root, 40, 4, 1);

        $this->assertSame(str_repeat(' ', 39).'A', $frame->getLine(0));
        $this->assertSame(39, $renderer->getWidgetRect($tail)?->col);
        $this->assertSame(39, $renderer->getWidgetRect($head)?->col);
    }

    public static function provideAlignedListCases(): iterable
    {
        yield 'nested list' => [true, false];
        yield 'after cached frame' => [false, true];
    }

    public function testAnAlignedAncestorDoesNotShiftTheRowsSkippedWithTheirGaps()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $page = new ContainerWidget();
        $page->setStyle((new Style())->withDirection(Direction::Vertical)->withAlign(Align::Right));
        $list = new ContainerWidget();
        $list->setStyle((new Style())->withDirection(Direction::Vertical)->withGap(1));
        $list->add($a = (new TextWidget('A'))->finalize());
        $list->add((new TextWidget('B'))->finalize());
        $page->add($list);
        $page->add(new TextWidget("T1\nT2\nT3\nT4\nT5"));
        $tui->add($page);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A', '', 'B'], ['T2', 'T3', 'T4', 'T5']], $this->screens($screen));
        $rect = $tui->getWidgetRect($a);

        $list->add(new ContainerWidget());
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', '', 'B'], ['T2', 'T3', 'T4', 'T5']], $this->screens($screen));
        $this->assertEquals($rect, $tui->getWidgetRect($a));
    }

    public function testARowSkippedByADetachedListGetsItsRectangleBackWhenTheListIsAttachedAgain()
    {
        [$tui, $screen] = $this->createScreenTui(6);
        $list = (new ContainerWidget())->expandVertically(true);
        $list->add($c1 = (new TextWidget("C1\nC2"))->finalize());
        $list->add((new TextWidget("C3\nC4\nC5\nC6"))->finalize());
        $list->add($live = new TextWidget('LIVE'));
        $footer = new TextWidget('FOOTER');
        $tui->add($list);
        $tui->add($footer);
        $tui->requestRender();
        $tui->processRender();
        $rect = $tui->getWidgetRect($c1);
        $live->setText('LIVE 2');
        $tui->requestRender();
        $tui->processRender();
        $this->assertNotNull($tui->getWidgetRect($c1));

        $tui->remove($list);
        $tui->remove($footer);
        $tui->add((new TextWidget('H'))->setStyle((new Style())->withHidden()));
        $tui->add($list);
        $tui->add($footer);
        $tui->requestRender();
        $tui->processRender();

        $this->assertEquals($rect, $tui->getWidgetRect($c1));
    }

    public function testBreakpointRevealsALiveRowAfterResizingACachedList()
    {
        $columns = 60;
        $screen = new ScreenBuffer($columns, 4);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('getColumns')->willReturnCallback(static function () use (&$columns): int {
            return $columns;
        });
        $terminal->method('getRows')->willReturn(4);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback($screen->write(...));
        $styles = (new StyleSheet())->addBreakpoint(50, '.narrow', (new Style())->withHidden());
        $tui = new Tui($styles, $terminal, null, null, null, null, true);
        $tui->start();
        $list = new ContainerWidget();
        $list->add((new TextWidget('A'))->finalize());
        $list->add((new TextWidget('H'))->addStyleClass('narrow'));
        $list->add($live = new TextWidget("1\n2\n3\n4"));
        $tui->add((new ContainerWidget())->setStyle((new Style())->withMaxColumns(20))->add($list));
        $tui->processRender();
        $live->setText("1\n2\n3\n5");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A'], ['1', '2', '3', '5']], $this->screens($screen));

        $columns = 40;
        $tui->requestRender(true);
        $tui->processRender();
        $live->setText("x\ny\nz");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A'], ['H', 'x', 'y', 'z']], $this->screens($screen));
    }

    public function testShowingACachedListRestoresItsSkippedRowsBeforeAHookChangesItsChildren()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $list = new ContainerWidget();
        $list->add($head = (new TextWidget('A'))->finalize());
        $list->add($live = new HookedTextWidget("1\n2\n3\n4"));
        $list->add($hidden = (new TextWidget('hidden'))->setStyle((new Style())->withHidden()));
        $wrapper = (new ContainerWidget())->add($list);
        $other = (new ContainerWidget())->setStyle((new Style())->withHidden());
        $other->add((new TextWidget('A'))->finalize());
        $other->add(new TextWidget("1\n2\n3\n5"));
        $tui->add($wrapper)->add($other);
        $tui->processRender();
        $live->setText("1\n2\n3\n5");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(-1, $tui->getWidgetRect($head)?->row);

        $wrapper->setStyle((new Style())->withHidden());
        $other->setStyle(null);
        $tui->requestRender();
        $tui->processRender();
        $this->assertNull($tui->getWidgetRect($head));
        $this->assertSame([['A'], ['1', '2', '3', '5']], $this->screens($screen));

        $wrapper->setStyle(null);
        $other->setStyle((new Style())->withHidden());
        $live->hook = static function () use ($list, $hidden): void {
            $list->remove($hidden);
        };
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A'], ['1', '2', '3', '5']], $this->screens($screen));
        $this->assertSame(-1, $tui->getWidgetRect($head)?->row);
    }

    public function testSkippedRowKeepsTheWidthOfItsListAfterItNarrows()
    {
        [$tui] = $this->createScreenTui(4);
        $list = new ContainerWidget();
        $list->add($head = (new TextWidget('A'))->finalize());
        $list->add(new TextWidget("1\n2\n3\n4"));
        $tui->add($list);
        $tui->processRender();
        $this->assertSame(40, $tui->getWidgetRect($head)?->columns);

        $list->setStyle((new Style())->withMaxColumns(20));
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame(20, $tui->getWidgetRect($head)?->columns);
    }

    public function testASecondRendererOfTheSameTreeDoesNotHideAChangedRowFromTheFirst()
    {
        $root = new ContainerWidget();
        for ($i = 0; $i < 30; ++$i) {
            $root->add($w = (new TextWidget("m$i"))->finalize());
            $head ??= $w;
        }
        $root->add($live = new TextWidget('start'));
        $first = new Renderer(null, null, true);
        $second = new Renderer(null, null, true);
        $first->renderFrame($root, 40, 8, 0);
        $live->setText('warm');
        $first->renderFrame($root, 40, 8, 29);
        $second->renderFrame($root, 40, 8, 29);
        $live->setText('two');
        $second->renderFrame($root, 40, 8, 29);

        $head->setText("changed\nextra");
        $second->renderFrame($root, 40, 8, 29);
        $live->setText('back');
        $frame = $first->renderFrame($root, 40, 8, 29);

        $this->assertSame('changed', trim($frame->getLine(0)));
    }

    public function testTwoRenderersWithDifferentSkipBoundariesPreserveBothWatches()
    {
        $root = new ContainerWidget();
        $items = [];
        for ($i = 0; $i < 30; ++$i) {
            $root->add($items[] = (new CountingTextWidget("m$i"))->finalize());
        }
        $root->add($live = new CountingTextWidget('live'));
        $wide = new Renderer(null, null, true);
        $narrow = new Renderer(null, null, true);
        $wide->renderFrame($root, 40, 8, 0);
        $narrow->renderFrame($root, 40, 8, 0);
        $live->setText('warm');
        $wide->renderFrame($root, 40, 8, 25);
        $narrow->renderFrame($root, 40, 8, 10);

        $items[15]->setText('m15 changed');
        $narrow->renderFrame($root, 40, 8, 10);
        $live->setText('after-15');
        $frame = $wide->renderFrame($root, 40, 8, 25);

        $this->assertSame('m15 changed', trim($frame->getLine(15)));

        $this->forgetVisits($items);
        $live->setText('warm-again');
        $wide->renderFrame($root, 40, 8, 25);
        $narrow->renderFrame($root, 40, 8, 10);
        $this->forgetVisits($items);

        $items[28]->setText('m28 changed');
        $wide->renderFrame($root, 40, 8, 25);
        $narrow->renderFrame($root, 40, 8, 10);

        $this->assertSame(0, $items[0]->visits);
        $this->assertSame(0, $items[9]->visits);
        $this->assertSame(1, $items[15]->visits);
    }

    public function testWatchedPrefixGenerationDropsPrefixOnWatchedEditAndPreservesItOnTailAppend()
    {
        $renderer = new Renderer(null, null, true);
        $root = new ContainerWidget();
        $items = [];
        for ($i = 0; $i < 6; ++$i) {
            $root->add($items[] = (new CountingTextWidget("m$i"))->finalize());
        }
        $root->add($live = new HookedTextWidget('live-0'));
        $renderer->renderFrame($root, 40, 4, 0);
        $live->setText('live-1');
        $renderer->renderFrame($root, 40, 4, 5);
        $this->forgetVisits($items);

        $live->hook = static function () use ($root): void {
            $root->add((new TextWidget('appended'))->finalize());
        };
        $live->setText('live-2');
        $renderer->renderFrame($root, 40, 4, 5);

        $this->assertSame([0, 0, 0, 0, 0], \array_slice(array_map(static fn (CountingTextWidget $w): int => $w->visits, $items), 0, 5));

        $live->setText('live-3');
        $renderer->renderFrame($root, 40, 4, 5);
        $this->assertSame([0, 0, 0, 0, 0], \array_slice(array_map(static fn (CountingTextWidget $w): int => $w->visits, $items), 0, 5));

        $items[2]->setText('m2 updated');
        $live->setText('live-4');
        $frame = $renderer->renderFrame($root, 40, 4, 5);

        $this->assertSame('m2 updated', trim($frame->getLine(2)));
        $this->assertSame([0, 0, 1, 1, 1], \array_slice(array_map(static fn (CountingTextWidget $w): int => $w->visits, $items), 0, 5));
        $this->assertSame(1, $items[2]->renders);
    }

    public function testRetainedFrameKeepsItsRowsWhenTheSkippedPrefixGrowsOrResets()
    {
        $renderer = new Renderer(null, null, true);
        $root = new ContainerWidget();
        $root->setStyle((new Style())->withDirection(Direction::Vertical)->withGap(1));
        $items = [];
        for ($i = 0; $i < 6; ++$i) {
            $root->add($items[] = (new TextWidget("msg-$i"))->finalize());
        }
        $root->add($live = new TextWidget('tail-0'));
        $renderer->renderFrame($root, 40, 4, 0);

        $live->setText('tail-1');
        $retained = $renderer->renderFrame($root, 40, 4, 9);
        $expected = ['msg-0', '', 'msg-1', '', 'msg-2', '', 'msg-3', '', 'msg-4', '', 'msg-5', '', 'tail-1'];

        $live->finalize();
        $root->add((new TextWidget('hidden'))->setStyle((new Style())->withHidden()));
        $root->add($live2 = new TextWidget('tail-2'));
        $renderer->renderFrame($root, 40, 4, 11);

        $live2->finalize();
        $root->add(new TextWidget('tail-3'));
        $renderer->renderFrame($root, 40, 4, 13);

        $items[0]->setText('MUTATED-0');
        $renderer->renderFrame($root, 40, 4, 13);
        $renderer->renderFrame($root, 24, 4, 0);

        $this->assertSame(\count($expected), \count($retained));
        $this->assertSame(40, $retained->getMaxVisibleWidth());
        $this->assertSame('msg-0', trim($retained->getLine(0)));
        $this->assertSame('msg-4', trim($retained->getLine(8)));
        $this->assertSame('tail-1', trim($retained->getLine(12)));
        $this->assertSame(['msg-2', '', 'msg-3'], array_map('trim', $retained->slice(4, 3)));
        $this->assertSame($expected, array_map('trim', $retained->toArray()));
        $this->assertSame($retained->toArray(), iterator_to_array($retained, false));
    }

    public function testAFillingChildAfterSkippedRowsCountsEachGapOnce()
    {
        [$tui, $screen] = $this->createScreenTui(12);
        $list = new ContainerWidget();
        $list->setStyle((new Style())->withDirection(Direction::Vertical)->withGap(1));
        $list->add((new TextWidget('A'))->finalize());
        $list->add((new TextWidget('B'))->finalize());
        $list->add($filling = new NumberedRowsWidget('F'));
        $filling->expandVertically(true);
        $list->add($tall = new TextWidget("T1\nT2\nT3\nT4\nT5\nT6\nT7\nT8"));
        $tui->add($list);
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['A', '', 'B'], ['', 'F1', '', 'T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'footer']], $this->screens($screen));

        $tall->setStyle((new Style())->withHidden());
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['A', '', 'B'], ['', 'F1', 'F2', 'F3', 'F4', 'F5', 'F6', 'F7', 'footer', '', '', '']], $this->screens($screen));
    }

    public function testAContainerThatKeysItsChildrenIsWalkedLikeAnyOther()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $keyed = new NamedChildrenContainer();
        $keyed->add((new TextWidget('header'))->finalize());
        $keyed->add($body = new TextWidget("B1\nB2\nB3\nB4"));
        $tui->add($keyed);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['header'], ['B1', 'B2', 'B3', 'B4']], $this->screens($screen));

        $body->setText("B1\nB2\nB3 changed\nB4");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['header'], ['B1', 'B2', 'B3 changed', 'B4']], $this->screens($screen));
    }

    public function testAContainerThatOrdersItsChildrenItselfIsWalkedInFull()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $ordered = new ReversedChildrenContainer();
        $ordered->add(new TextWidget("L1\nL2\nL3"));
        $ordered->add((new TextWidget('A'))->finalize());
        $ordered->add($b = (new TextWidget('B'))->finalize());
        $tui->add($ordered);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['B'], ['A', 'L1', 'L2', 'L3']], $this->screens($screen));

        $ordered->setStyle((new Style())->withDirection(Direction::Vertical));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([['B'], ['A', 'L1', 'L2', 'L3']], $this->screens($screen));

        $b->setText("B1\nB2");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame([['B', 'B2'], ['A', 'L1', 'L2', 'L3']], $this->screens($screen));
    }

    public function testSkippedRowMovesWhenAnAncestorShiftsTheListHorizontally()
    {
        [$tui] = $this->createScreenTui(4);
        $list = new ContainerWidget();
        $list->add($head = (new TextWidget('head'))->finalize());
        $list->add($live = new TextWidget("L1\nL2\nL3\n0"));
        $wrap = (new ContainerWidget())->setStyle(Style::padding([0, 1, 0, 0]))->add($list);
        $tui->add($wrap);
        $tui->requestRender();
        $tui->processRender();
        $live->setText("L1\nL2\nL3\n1");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(0, $tui->getWidgetRect($head)?->col);

        $wrap->setStyle(Style::padding([0, 0, 0, 1]));
        $live->setText("L1\nL2\nL3\n2");
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame(1, $tui->getWidgetRect($list)?->col);
        $this->assertSame(1, $tui->getWidgetRect($live)?->col);
        $this->assertSame(1, $tui->getWidgetRect($head)?->col);
    }

    public function testStaleChildIndexDoesNotSkipInvalidatingAWatchedChild()
    {
        $renderer = new Renderer(null, null, true);
        $list = new ContainerWidget();
        $list->add($head = (new TextWidget('head'))->finalize());
        $list->add(new TextWidget('other'));
        $list->add($live = new TextWidget("L1\nL2\nL3\n0"));
        $renderer->renderFrame($list, 40, 4, 0);
        $live->setText("L1\nL2\nL3\n1");
        $renderer->renderFrame($list, 40, 4, 1);
        $this->assertSame(1, $renderer->getCommittedLineCount());

        if (property_exists($list, 'childIndexes')) {
            // Simulate a recycled object id after unserialize() pointing the watched child past the prefix.
            $prop = new \ReflectionProperty(ContainerWidget::class, 'childIndexes');
            $indexes = $prop->getValue($list);
            $indexes[spl_object_id($head)] = 1;
            $prop->setValue($list, $indexes);
        }

        $head->finalize(false);
        $live->setText("L1\nL2\nL3\n2");
        $renderer->renderFrame($list, 40, 4, 1);

        $this->assertSame(0, $renderer->getCommittedLineCount());
    }

    #[DataProvider('provideInheritedColorReplayCases')]
    public function testInheritedColorChangeRefreshesRowsEvenBeforeASkipPrefixIsWarmed(bool $warm)
    {
        $renderer = new Renderer(null, null, true);
        $root = new ContainerWidget();
        $box = (new ContainerWidget())->setStyle((new Style())->withColor('red'));
        $list = new ContainerWidget();
        $head = (new TextWidget('Hello'))->setStyle((new Style())->withBorder([1]))->finalize();
        $list->add($head);
        $list->add($live = new TextWidget("B\nC\nD\nE"));
        $root->add($box->add($list));

        $before = $renderer->renderFrame($root, 20, 4, 0)->getLine(0);
        $this->assertStringContainsString("\x1b[31m", $before);

        if ($warm) {
            $live->setText("B\nC\nD\nF");
            $renderer->renderFrame($root, 20, 4, 3);
        }

        $box->setStyle((new Style())->withColor('green'));
        $after = $renderer->renderFrame($root, 20, 4, 3)->getLine(0);
        $replay = $renderer->renderFrame($root, 20, 4, 0)->getLine(0);

        $this->assertStringContainsString("\x1b[32m", $after);
        $this->assertStringNotContainsString("\x1b[31m", $after);
        $this->assertStringContainsString("\x1b[32m", $replay);
        $this->assertStringNotContainsString("\x1b[31m", $replay);
    }

    public static function provideInheritedColorReplayCases(): iterable
    {
        yield 'cold prefix' => [false];
        yield 'warmed prefix' => [true];
    }

    private function forgetVisits(array $widgets): void
    {
        array_map(static fn (CountingTextWidget $widget) => $widget->visits = $widget->renders = 0, $widgets);
    }

    private function screens(ScreenBuffer $screen): array
    {
        $trim = static fn (array $lines): array => array_map(static fn (string $line): string => rtrim($line), $lines);

        return [$trim($screen->getScrollback()), $trim($screen->getLines())];
    }

    private function createLongList(int $rows): array
    {
        [$tui, $screen] = $this->createScreenTui($rows);
        $list = new ContainerWidget();
        $list->setStyle((new Style())->withDirection(Direction::Vertical)->withGap(1));
        $committed = [];
        for ($i = 0; $i < 4; ++$i) {
            $list->add($committed[] = (new CountingTextWidget("A{$i}\nB{$i}"))->finalize());
        }
        $list->add($tail = new CountingTextWidget("L1\nL2"));
        $tui->add($list);
        $tui->requestRender();
        $tui->processRender();

        return [$tui, $screen, $list, $committed, $tail];
    }

    private function createScreenTui(int $rows): array
    {
        $screen = new ScreenBuffer(40, $rows);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn($rows);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback($screen->write(...));
        $tui = new Tui(null, $terminal, null, null, null, null, true);
        $tui->start();

        return [$tui, $screen];
    }
}

class CountingTextWidget extends TextWidget
{
    public int $visits = 0;
    public int $renders = 0;

    public function beforeRender(): void
    {
        ++$this->visits;
    }

    public function render(RenderContext $context): array
    {
        ++$this->renders;

        return parent::render($context);
    }
}

final class EmptyWidget extends AbstractWidget
{
    public function render(RenderContext $context): array
    {
        return [];
    }
}

final class HookedTextWidget extends TextWidget
{
    public ?\Closure $hook = null;

    public function beforeRender(): void
    {
        if (null !== $hook = $this->hook) {
            $this->hook = null;
            $hook($this);
        }
    }
}

final class NumberedRowsWidget extends AbstractWidget implements VerticallyExpandableInterface
{
    private bool $expanded = false;

    public function __construct(private readonly string $label)
    {
    }

    public function expandVertically(bool $expand): static
    {
        $this->expanded = $expand;
        $this->invalidate();

        return $this;
    }

    public function isVerticallyExpanded(): bool
    {
        return $this->expanded;
    }

    public function render(RenderContext $context): array
    {
        $rows = $context->getRows();

        return 0 < $rows ? array_map(fn (int $row): string => $this->label.$row, range(1, $rows)) : [];
    }
}

final class NamedChildrenContainer extends ContainerWidget
{
    /** @var array<string, AbstractWidget> */
    private array $named = [];

    public function add(AbstractWidget $widget): static
    {
        $this->named['part'.\count($this->named)] = $widget;

        return parent::add($widget);
    }

    public function all(): array
    {
        return $this->named;
    }
}

final class ReversedChildrenContainer extends ContainerWidget
{
    /** @var list<AbstractWidget> */
    private array $added = [];

    public function add(AbstractWidget $widget): static
    {
        $this->added[] = $widget;

        return parent::add($widget);
    }

    public function all(): array
    {
        return array_reverse($this->added);
    }
}
