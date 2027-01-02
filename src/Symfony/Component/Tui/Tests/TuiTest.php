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
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Revolt\EventLoop;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Event\TickEvent;
use Symfony\Component\Tui\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\CursorShape;
use Symfony\Component\Tui\Style\Direction;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Style\TextAlign;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\CollapsibleWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\EditorWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\MarkdownWidget;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TabPosition;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\Tui\Widget\TextWidget;

class TuiTest extends TestCase
{
    public function testLegacyAndVirtualWidgetRectCoordinatesAreUnchanged()
    {
        [$legacy] = $this->createScreenTui(4, false);
        foreach ([$legacy, new Tui(null, new VirtualTerminal(40, 4), null, null, null, null, true)] as $tui) {
            $tui->add((new TextWidget("A\nB\nC\nD\nE\nF"))->finalize());
            $tui->add($footer = new TextWidget('footer'));
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame(6, $tui->getWidgetRect($footer)?->row);
        }
    }

    public function testEntirelyOffscreenWidgetRectsRemainUnclipped()
    {
        [$tui] = $this->createScreenTui(4);
        $tui->add($first = (new TextWidget('A'))->finalize());
        $tui->add((new TextWidget("B\nC\nD\nE\nF"))->finalize());
        $tui->add($input = new TextWidget('input'));
        $tui->add((new TextWidget("P1\nP2\nP3\nP4\nP5\nP6"))->transient());
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        foreach ([$first, $input] as $widget) {
            $this->assertSame(-4, $tui->getWidgetRect($widget)?->row);
            $this->assertSame(1, $tui->getWidgetRect($widget)?->rows);
        }
    }

    #[DataProvider('displayedWidgetLayouts')]
    public function testWidgetRectUsesTheDisplayedRow(int $rows, string $committed, string $popupText, bool $hidePopup, int $expectedFooter, int $expectedPrefix, ?int $expectedPopup)
    {
        [$tui, $screen] = $this->createScreenTui($rows);
        $tui->add($prefix = (new TextWidget($committed))->finalize());
        $tui->add($popup = (new TextWidget($popupText))->transient());
        $tui->add($footer = new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        if ($hidePopup) {
            $popup->setStyle((new Style())->withHidden());
            $tui->requestRender();
            $tui->processRender();
        }
        $this->assertSame($expectedFooter, $tui->getWidgetRect($footer)?->row);
        $this->assertSame('footer', rtrim($screen->getLines()[$expectedFooter]));
        $this->assertSame($expectedPrefix, $tui->getWidgetRect($prefix)?->row);
        if (!$hidePopup) {
            $this->assertSame($expectedPopup, $tui->getWidgetRect($popup)?->row);
        }
    }

    public static function displayedWidgetLayouts(): iterable
    {
        yield 'footer follows committed rows after shrink' => [8, 'A', "P1\nP2\nP3\nP4", true, 1, 0, null];
        yield 'committed history' => [4, "A\nB\nC\nD\nE\nF", '', false, 3, -3, null];
        yield 'clipped live rows' => [4, 'A', "P1\nP2\nP3\nP4\nP5\nP6", false, 3, 0, -3];
    }

    #[DataProvider('popupWrappers')]
    public function testCommittedRowsKeepATransientChildsGapLasting(bool $wrapped)
    {
        [$tui, $screen] = $this->createScreenTui(2);
        $container = new ContainerWidget();
        $container->setStyle((new Style())->withGap(1));
        $final = (new TextWidget('A'))->finalize();
        if ($wrapped) {
            $child = new ContainerWidget();
            $child->add($final);
        } else {
            $child = $final;
        }
        $container->add($child->transient());
        $container->add(new TextWidget('footer'));
        $tui->add($container);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['A'], $screen->getScrollback());
        $this->assertSame(['', 'footer'], array_map('rtrim', $screen->getLines()));
    }

    public function testHorizontalStatusRowsStayLastingWhenAPopupDisappears()
    {
        [$tui, $screen] = $this->createScreenTui(7);
        $container = new ContainerWidget();
        $container->setStyle((new Style())->withGap(1));
        $container->add((new TextWidget("A\nB\nC"))->finalize());
        $horizontal = new ContainerWidget();
        $horizontal->setStyle((new Style())->withDirection(Direction::Horizontal));
        $horizontal->add(new TextWidget("S1\nS2\nS3"));
        $horizontal->add($popup = (new TextWidget("P1\nP2\nP3"))->transient());
        $container->add($horizontal);
        $container->add(new TextWidget('footer'));
        $tui->add($container);
        foreach ([false, true] as $hidden) {
            $popup->setStyle((new Style())->withHidden($hidden));
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame(['A', 'B'], $screen->getScrollback());
        }
    }

    public function testFillWrapperRowsStayLastingWhenAPopupDisappears()
    {
        [$tui, $screen] = $this->createScreenTui(5);
        $tui->add((new TextWidget("A\nB\nC\nD"))->finalize());
        $wrapper = new ContainerWidget();
        $wrapper->expandVertically(true);
        $wrapper->add($popup = (new TextWidget('popup'))->transient());
        $tui->add($wrapper);
        $tui->add(new TextWidget('footer'));
        foreach ([false, true] as $hidden) {
            $popup->setStyle((new Style())->withHidden($hidden));
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame(['A'], $screen->getScrollback());
        }
    }

    public function testAnInjectedRendererMustDeriveCommittedRegions()
    {
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('isVirtual')->willReturn(false);

        // Virtual terminals never render committed regions, so their renderer needs nothing.
        new Tui(null, new VirtualTerminal(40, 4), null, null, new Renderer(), null, true);
        new Tui(null, $terminal, null, null, new Renderer(null, null, true), null, true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The renderer must be created with committedRegions: true when Tui renders committed regions.');
        new Tui(null, $terminal, null, null, new Renderer(), null, true);
    }

    public function testFlagsDoNotChangeOutputWhenCommittedRegionsAreDisabled()
    {
        $outputs = ['', ''];
        foreach ([false, true] as $index => $flagged) {
            $terminal = $this->createStub(TerminalInterface::class);
            $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
            $terminal->method('getColumns')->willReturn(40);
            $terminal->method('getRows')->willReturn(5);
            $terminal->method('isVirtual')->willReturn(false);
            $terminal->method('write')->willReturnCallback(static function (string $data) use (&$outputs, $index): void {
                $outputs[$index] .= $data;
            });
            $tui = new Tui(null, $terminal);
            $tui->add((new TextWidget("A\nB\nC\nD"))->finalize($flagged));
            $tui->add($popup = (new TextWidget("P1\nP2\nP3"))->transient($flagged));
            $tui->add(new TextWidget('footer'));
            $tui->requestRender();
            $tui->processRender();
            $popup->setText('P1');
            $tui->requestRender();
            $tui->processRender();
        }
        $this->assertSame($outputs[0], $outputs[1]);
    }

    public function testHorizontalFinalSiblingsCommitTheEntireHeight()
    {
        [$tui, $screen] = $this->createScreenTui(3);
        $horizontal = new ContainerWidget();
        $horizontal->setStyle((new Style())->withDirection(Direction::Horizontal));
        $horizontal->add((new TextWidget("A\nB\nC"))->finalize());
        $horizontal->add((new TextWidget('side'))->finalize());
        $tui->add($horizontal);
        $tui->add(new TextWidget('input'));
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['A'.str_repeat(' ', 19).'side', 'B'], array_map('rtrim', $screen->getScrollback()));
        $this->assertSame(['C', 'input', 'footer'], array_map('rtrim', $screen->getLines()));
    }

    #[DataProvider('changesAboveScrolledCommittedRows')]
    public function testAFullRenderReplaysRowsChangedAboveScrolledCommittedOnes(string $change, array $expectedScrollback)
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add($a = (new TextWidget("A1\nA2"))->finalize());
        $messages = [];
        for ($i = 1; $i <= 4; ++$i) {
            $tui->add($messages[$i] = (new TextWidget("m$i"))->finalize());
        }
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['A1', 'A2', 'm1'], $screen->getScrollback());
        $this->assertSame(['m2', 'm3', 'm4', 'footer'], array_map('rtrim', $screen->getLines()));

        // Rows above a finalized widget may only change together with a full render.
        match ($change) {
            'shrunk' => $a->setText('Y1'),
            'grown' => $a->setText("Y1\nY2\nY3"),
            'changed in place' => $a->setText("X1\nX2"),
            'removed' => $tui->remove($messages[1]),
        };
        $tui->requestRender(true);
        $tui->processRender();
        $this->assertSame($expectedScrollback, $screen->getScrollback());
        $this->assertSame(['m2', 'm3', 'm4', 'footer'], array_map('rtrim', $screen->getLines()));
    }

    public static function changesAboveScrolledCommittedRows(): iterable
    {
        yield 'shrunk' => ['shrunk', ['Y1', 'm1']];
        yield 'grown' => ['grown', ['Y1', 'Y2', 'Y3', 'm1']];
        yield 'changed in place' => ['changed in place', ['X1', 'X2', 'm1']];
        yield 'removed' => ['removed', ['A1', 'A2']];
    }

    public function testTransientPopupBeforeAnyCommittedContentDoesNotScroll()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add((new TextWidget(''))->finalize());
        $tui->add(new TextWidget('input'));
        $tui->add($popup = (new TextWidget("P1\nP2\nP3\nP4"))->transient());
        $tui->add(new TextWidget('footer'));
        foreach ([true, false, true] as $hidden) {
            $popup->setStyle((new Style())->withHidden($hidden));
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame([], $screen->getScrollback());
            $this->assertSame($hidden ? ['input', 'footer', '', ''] : ['P2', 'P3', 'P4', 'footer'], array_map('rtrim', $screen->getLines()));
        }
    }

    #[DataProvider('popupWrappers')]
    public function testTransientChildGapDoesNotPushCommittedRows(bool $wrapped)
    {
        [$tui, $screen] = $this->createScreenTui(5);
        $container = new ContainerWidget();
        $container->setStyle((new Style())->withGap(1));
        $container->add((new TextWidget("A\nB\nC"))->finalize());
        $popup = (new TextWidget('popup'))->transient();
        $wrapper = new ContainerWidget();
        if ($wrapped) {
            $wrapper->add($popup);
        }
        $container->add($wrapped ? $wrapper : $popup);
        $container->add(new TextWidget('footer'));
        $tui->add($container);
        foreach ([true, false, true] as $hidden) {
            $popup->setStyle((new Style())->withHidden($hidden));
            $tui->requestRender();
            $tui->processRender();
            $this->assertSame([], $screen->getScrollback());
            $this->assertSame($hidden ? ['A', 'B', 'C', '', 'footer'] : ['A', '', 'popup', '', 'footer'], array_map('rtrim', $screen->getLines()));
        }
    }

    public static function popupWrappers(): iterable
    {
        yield 'direct' => [false];
        yield 'nested' => [true];
    }

    public function testStopAfterAllTransientContentVanishesReturnsToOrigin()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add($popup = (new TextWidget("P1\nP2\nP3\nP4"))->transient());
        $tui->requestRender();
        $tui->processRender();
        $popup->setStyle((new Style())->withHidden());
        $tui->requestRender();
        $tui->processRender();
        $tui->stop();
        $screen->write('SHELL');
        $this->assertSame(['SHELL', '', '', ''], array_map('rtrim', $screen->getLines()));
        $this->assertSame([], $screen->getScrollback());
    }

    #[DataProvider('vanishingBlockKinds')]
    public function testStopFollowsTheFooterAfterALiveBlockVanishes(bool $transient)
    {
        [$tui, $screen] = $this->createScreenTui(8);
        $tui->add((new TextWidget('final'))->finalize());
        $tui->add($popup = (new TextWidget("P1\nP2\nP3\nP4"))->transient($transient));
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $popup->setStyle((new Style())->withHidden());
        $tui->requestRender();
        $tui->processRender();
        $tui->stop();
        $screen->write('SHELL');
        $this->assertSame(['final', 'footer', 'SHELL', '', '', '', '', ''], array_map('rtrim', $screen->getLines()));
        $this->assertSame([], $screen->getScrollback());
    }

    public static function vanishingBlockKinds(): iterable
    {
        yield 'lasting' => [false];
        yield 'transient' => [true];
    }

    public function testProcessRenderPassesWidgetRegionsToTheWriter()
    {
        $screen = new ScreenBuffer(40, 5);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn(5);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback($screen->write(...));
        $tui = new Tui(null, $terminal, null, null, null, null, true);
        $tui->add((new TextWidget("A\nB\nC\nD"))->finalize());
        $tui->add($popup = (new TextWidget('popup'))->transient());
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([], $screen->getScrollback());
        $this->assertSame(['A', 'B', 'C', 'popup', 'footer'], array_map('rtrim', $screen->getLines()));
        $popup->setText("popup\nsecond");
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([], $screen->getScrollback());
        $this->assertSame(['A', 'B', 'popup', 'second', 'footer'], array_map('rtrim', $screen->getLines()));
    }

    public function testRejectsTerminalUsingDifferentEventDispatcher()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The terminal must use the TUI event dispatcher.');

        new Tui(
            terminal: new VirtualTerminal(),
            eventDispatcher: new EventDispatcher(),
        );
    }

    public function testBasicRender()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $tui->add(new TextWidget('Hello World'));

        $tui->start();
        $tui->processRender();

        $output = $terminal->getOutput();
        $this->assertStringContainsString('Hello World', $output);
    }

    public function testGetWidgetRectReturnsWhereAWidgetWasDrawn()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($first = new TextWidget("First\nSecond"));
        $tui->add($third = new TextWidget('Third'));

        $tui->start();
        $tui->processRender();

        $this->assertSame(0, $tui->getWidgetRect($first)?->row);
        $this->assertSame(2, $tui->getWidgetRect($first)?->rows);
        $this->assertSame(2, $tui->getWidgetRect($third)?->row, 'A widget starts where the one above it ends.');
    }

    public function testAllReturnsTheWidgetsAddedToTheRoot()
    {
        $tui = new Tui(null, new VirtualTerminal());

        $this->assertSame([], $tui->all());

        $tui->add($first = new TextWidget('First'));
        $tui->add($container = new ContainerWidget());
        $container->add(new TextWidget('Nested'));

        $this->assertSame([$first, $container], $tui->all(), 'Only the direct children of the root are listed.');

        $tui->remove($first);
        $this->assertSame([$container], $tui->all());

        $tui->clear();
        $this->assertSame([], $tui->all());
    }

    public function testGetWidgetRectReturnsNullForAWidgetThatWasNotDrawn()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add(new TextWidget('Drawn'));

        $tui->start();
        $tui->processRender();

        $this->assertNull($tui->getWidgetRect(new TextWidget('Never added')));
    }

    public function testGetWidgetRectReturnsNullForAWidgetThatIsNotDrawnAnymore()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $tui->add($emptied = new TextWidget('Emptied'));
        $tui->add($hidden = new ContainerWidget());
        $hidden->add($hiddenChild = new TextWidget('Hidden'));
        $tui->add($removed = new ContainerWidget());
        $removed->add($removedChild = new TextWidget('Removed'));
        $tui->add($last = new TextWidget('Last'));

        $tui->start();
        $tui->processRender();

        $emptied->setText('');
        $hidden->setStyle(new Style()->withHidden());
        $tui->remove($removed);
        $tui->requestRender();
        $tui->processRender();

        $this->assertNull($tui->getWidgetRect($emptied));
        $this->assertNull($tui->getWidgetRect($hidden));
        $this->assertNull($tui->getWidgetRect($hiddenChild));
        $this->assertNull($tui->getWidgetRect($removed));
        $this->assertNull($tui->getWidgetRect($removedChild));
        $this->assertSame(0, $tui->getWidgetRect($last)?->row);
    }

    public function testMultipleComponents()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $tui->add(new TextWidget('First'));
        $tui->add(new TextWidget('Second'));

        $tui->start();
        $tui->processRender();

        $output = $terminal->getOutput();
        $this->assertStringContainsString('First', $output);
        $this->assertStringContainsString('Second', $output);
    }

    public function testContainerOperations()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->start();

        $text = new TextWidget('Hello');
        $tui->add($text);
        $tui->processRender();

        $this->assertStringContainsString('Hello', $terminal->getOutput());

        $terminal->clearOutput();
        $tui->remove($text);
        $tui->requestRender();
        $tui->processRender();

        $this->assertStringNotContainsString('Hello', $terminal->getOutput());

        $tui->stop();
    }

    public function testClear()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->start();

        $tui->add(new TextWidget('One'));
        $tui->add(new TextWidget('Two'));
        $tui->processRender();

        $output = $terminal->getOutput();
        $this->assertStringContainsString('One', $output);
        $this->assertStringContainsString('Two', $output);

        $terminal->clearOutput();
        $tui->clear();
        $tui->requestRender();
        $tui->processRender();

        $output = $terminal->getOutput();
        $this->assertStringNotContainsString('One', $output);
        $this->assertStringNotContainsString('Two', $output);

        $tui->stop();
    }

    #[DataProvider('provideDirections')]
    public function testDescendantsChangedWhileDetachedAreRenderedOnceAttachedAgain(Direction $direction)
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($parent = new ContainerWidget()->setStyle(new Style(direction: $direction)));
        $parent->add($outer = new ContainerWidget());
        $outer->add($inner = new ContainerWidget());
        $inner->add($text = new TextWidget('Before'));

        $tui->start();
        $tui->processRender();
        $this->assertStringContainsString('Before', $terminal->getOutput());

        $parent->remove($outer);
        $text->setText('After');
        $terminal->clearOutput();
        $parent->add($outer);
        $tui->requestRender(true);
        $tui->processRender();

        $this->assertStringContainsString('After', $terminal->getOutput());
        $this->assertStringNotContainsString('Before', $terminal->getOutput());
    }

    #[DataProvider('provideDirections')]
    public function testUnchangedWidgetsAreNotRenderedAgainOnceAttachedAgain(Direction $direction)
    {
        $widget = new class extends AbstractWidget {
            public int $renders = 0;

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return ['Unchanged'];
            }
        };
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($parent = new ContainerWidget()->setStyle(new Style(direction: $direction)));
        $parent->add($outer = new ContainerWidget());
        $outer->add($inner = new ContainerWidget());
        $inner->add($widget);

        $tui->start();
        $tui->processRender();
        $renders = $widget->renders;

        $parent->remove($outer);
        $terminal->clearOutput();
        $parent->add($outer);
        $tui->requestRender(true);
        $tui->processRender();

        $this->assertStringContainsString('Unchanged', $terminal->getOutput());
        $this->assertSame($renders, $widget->renders);
    }

    /**
     * @return iterable<string, array{Direction}>
     */
    public static function provideDirections(): iterable
    {
        yield 'vertical' => [Direction::Vertical];
        yield 'horizontal' => [Direction::Horizontal];
    }

    public function testFocus()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $text = new TextWidget('Hello');
        $tui->add($text);

        $this->assertNull($tui->getFocus());

        $tui->setFocus($text);
        $this->assertSame($text, $tui->getFocus());

        $tui->setFocus(null);
        $this->assertNull($tui->getFocus());
    }

    public function testRootAutoFocusesFirstFocusable()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $tui->add(new TextWidget('Hello'));

        $input = new InputWidget();
        $tui->add($input);

        $this->assertSame($input, $tui->getFocus());
    }

    public function testFocusKeysFollowTheRowsOfTheScreen()
    {
        $tui = new Tui(terminal: new VirtualTerminal(40, 10));
        $tui->add($top = new ContainerWidget())->add($bottom = new ContainerWidget());
        foreach ([$bottom, $top, $bottom, $top] as $container) {
            $container->add(new InputWidget());
        }
        $tui->setFocus($top->all()[0]);

        $rows = [];
        for ($i = 0; $i < 4; ++$i) {
            $tui->requestRender();
            $tui->processRender();
            $rows[] = $tui->getWidgetRect($tui->getFocus())->row;
            $tui->handleInput("\x1b[17~");
        }

        $this->assertSame([0, 1, 2, 3], $rows);
    }

    #[DataProvider('provideComposites')]
    public function testPositionsOfTheContentOfComposites(\Closure $composite, int $row, int $col)
    {
        $content = new ContainerWidget();
        $content->setStyle(new Style()->withPadding([0, 0, 0, 2]));
        $content->add(new TextWidget('first'))->add($text = new TextWidget('second'));

        $tui = new Tui(terminal: new VirtualTerminal(40, 20));
        $tui->add($header = new TextWidget('header'));
        $tui->add($widget = $composite($content)->setStyle(new Style()->withBorder([1])->withPadding([0, 1])));
        $render = static function () use ($tui): void {
            $tui->requestRender();
            $tui->processRender();
        };

        $render();
        $this->assertSame([$row, $col, 2], [$tui->getWidgetRect($content)?->row, $tui->getWidgetRect($content)?->col, $tui->getWidgetRect($content)?->rows]);
        $this->assertSame([$row + 1, $col + 2], [$tui->getWidgetRect($text)?->row, $tui->getWidgetRect($text)?->col]);

        // The composite is moved from its cache, then rendered again with its content in the cache
        $header->setText("header\non two lines");
        $render();
        $this->assertSame($row + 2, $tui->getWidgetRect($text)?->row);
        $header->setText('header');
        $widget->invalidate();
        $render();
        $this->assertSame($row, $tui->getWidgetRect($content)?->row);
        $this->assertSame($row + 1, $tui->getWidgetRect($text)?->row);

        $content->setStyle(new Style()->withHidden());
        $render();
        $this->assertNull($tui->getWidgetRect($content));
        $this->assertNull($tui->getWidgetRect($text));
    }

    /**
     * @return iterable<string, array{\Closure(AbstractWidget): AbstractWidget, int, int}>
     */
    public static function provideComposites(): iterable
    {
        $tabs = static fn (TabPosition $position) => static fn (AbstractWidget $content) => new TabsWidget()->setPosition($position)->add($content, 'Tab');

        yield 'tabs at the top' => [$tabs(TabPosition::Top), 5, 2];
        yield 'tabs at the bottom' => [$tabs(TabPosition::Bottom), 2, 2];
        yield 'tabs on the left' => [$tabs(TabPosition::Left), 3, 11];
        yield 'tabs on the right' => [$tabs(TabPosition::Right), 3, 2];
        yield 'collapsible' => [static fn (AbstractWidget $content) => new CollapsibleWidget('Summary', $content, true), 3, 2];
    }

    public function testPositionOfATextAlignedComposite()
    {
        $tui = new Tui(terminal: new VirtualTerminal(20, 5));
        $tui->add(new CollapsibleWidget('Summary', $text = new TextWidget('text'), true)->setStyle(new Style()->withTextAlign(TextAlign::Right)));
        $tui->requestRender();
        $tui->processRender();

        // The widest line, "▼ Summary", takes 9 of the 20 columns
        $this->assertSame([1, 11], [$tui->getWidgetRect($text)?->row, $tui->getWidgetRect($text)?->col]);
    }

    public function testPositionsInAMeasuredComposite()
    {
        $tui = new Tui(terminal: new VirtualTerminal(40, 10));
        $tui->add($row = new ContainerWidget()->setStyle(new Style()->withDirection(Direction::Horizontal)));
        $row->add($sibling = new TextWidget('left'));
        $row->add($box = new ContainerWidget()->setStyle(new Style()->withFlex(0)));
        $box->add(new CollapsibleWidget('Summary', $text = new TextWidget('text'), true));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([1, 31], [$tui->getWidgetRect($text)?->row, $tui->getWidgetRect($text)?->col]);

        // The box is measured again, and drawn from its cache
        $sibling->setText('other');
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame([1, 31], [$tui->getWidgetRect($text)?->row, $tui->getWidgetRect($text)?->col]);
    }

    public function testPositionsInACompositeThatDoesNotTellWhereItDrawsItsChild()
    {
        $composite = new class(new CollapsibleWidget('Summary', $text = new TextWidget('text'), true)) extends AbstractWidget implements ParentInterface {
            public function __construct(
                private AbstractWidget $child,
            ) {
            }

            public function all(): array
            {
                return [$this->child];
            }

            public function render(RenderContext $context): array
            {
                return ['title', ...$this->getContext()->renderWidget($this->child, $context)];
            }
        };
        $tui = new Tui(terminal: new VirtualTerminal(20, 5));
        $tui->add($composite);
        $tui->requestRender();
        $tui->processRender();

        $this->assertNotNull($tui->getWidgetRect($composite));
        $this->assertNull($tui->getWidgetRect($text));
    }

    public function testExpandedContentOfACompositeKeepsItsRows()
    {
        $content = new ContainerWidget();
        $content->add(new ContainerWidget()->expandVertically(true))->add($footer = new TextWidget('footer'));
        $tui = new Tui(terminal: $terminal = new VirtualTerminal(20, 6));
        $tui->add(new CollapsibleWidget('Summary', $content, true));
        $tui->requestRender();
        $tui->processRender();

        $screen = new ScreenBuffer(20, 6);
        $screen->write($terminal->getOutput());
        $this->assertStringStartsWith('footer', $screen->getLines()[5]);
        $this->assertSame(5, $tui->getWidgetRect($footer)?->row);
    }

    public function testPositionOfAChildThatACompositeStopsDrawing()
    {
        $composite = new class($text = new TextWidget('text')) extends AbstractWidget implements ParentInterface {
            public bool $drawn = true;

            public function __construct(
                private AbstractWidget $child,
            ) {
            }

            public function all(): array
            {
                return [$this->child];
            }

            public function render(RenderContext $context): array
            {
                return ['title', ...($this->drawn ? $this->getContext()->renderWidgetAt($this->child, $context, 1, 0) : [])];
            }
        };
        $tui = new Tui(terminal: new VirtualTerminal(20, 5));
        $tui->add($composite);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(1, $tui->getWidgetRect($text)?->row);

        $composite->drawn = false;
        $composite->invalidate();
        $tui->requestRender();
        $tui->processRender();
        $this->assertNull($tui->getWidgetRect($text));
    }

    #[DataProvider('provideSteadyCursorShapes')]
    public function testFocusedWidgetSetsASteadyCursor(AbstractWidget $widget, CursorShape $shape, string $expected)
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(new StyleSheet([$widget::class.'::cursor' => new Style(cursorShape: $shape)]), $terminal);
        $tui->add($widget);

        $tui->start();
        $tui->processRender();

        $this->assertStringContainsString($expected, $terminal->getOutput());
    }

    /**
     * @return iterable<string, array{AbstractWidget, CursorShape, string}>
     */
    public static function provideSteadyCursorShapes(): iterable
    {
        yield 'block in an input' => [new InputWidget(), CursorShape::SteadyBlock, "\x1b[2 q"];
        yield 'underline in an input' => [new InputWidget(), CursorShape::SteadyUnderline, "\x1b[4 q"];
        yield 'bar in an editor' => [new EditorWidget(), CursorShape::SteadyBar, "\x1b[6 q"];
    }

    #[TestWith(['red', '#cd0000'])]
    #[TestWith(['#12ab9f', '#12ab9f'])]
    public function testCursorColor(string $color, string $expected)
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(new StyleSheet([
            InputWidget::class.'::cursor' => new Style()->withColor($color),
            EditorWidget::class.'::cursor' => new Style()->withColor($color),
        ]), $terminal);
        $tui->add($input = new InputWidget())->add($editor = new EditorWidget())->add($plain = new InputWidget());
        $plain->addStyleClass('plain');
        $tui->addStyleSheet(new StyleSheet(['.plain::cursor' => new Style()->withColor('default')]));
        $render = static function (AbstractWidget $focused) use ($tui, $terminal): string {
            $terminal->clearOutput();
            $tui->setFocus($focused);
            $tui->requestRender();
            $tui->processRender();

            return $terminal->getOutput();
        };

        $tui->start();
        $this->assertStringContainsString("\x1b]12;".$expected."\x07", $render($input));
        $this->assertStringNotContainsString("\x1b]12;", $render($editor), 'The color is only written when it changes.');
        $this->assertStringContainsString("\x1b]112\x07", $render($plain));
        $this->assertStringContainsString("\x1b]12;".$expected."\x07", $render($editor));

        $editor->setPlaceholder('Message');
        $this->assertStringNotContainsString("\x1b]112\x07", $render($editor), 'The color also applies on a placeholder.');

        $terminal->clearOutput();
        $tui->stop();
        $this->assertStringContainsString("\x1b]112\x07", $terminal->getOutput());

        $tui->start();
        $this->assertStringContainsString("\x1b]12;".$expected."\x07", $render($editor));
    }

    public function testCursorColorIsLeftAloneByDefault()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add(new InputWidget());
        $tui->start();
        $tui->processRender();
        $tui->stop();

        $this->assertStringNotContainsString("\x1b]12;", $terminal->getOutput());
        $this->assertStringNotContainsString("\x1b]112", $terminal->getOutput());
    }

    public function testRequestRenderForce()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $tui->add(new TextWidget('Hello'));

        $tui->start();
        $tui->processRender();

        // Force re-render should work
        $tui->requestRender(true);
        $tui->processRender();

        $this->assertStringContainsString('Hello', $terminal->getOutput());
    }

    public function testStyleSheetAddedAfterTheFirstFrameIsApplied()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add(new TextWidget('Top')->addStyleClass('title'));
        $tui->add($outer = new ContainerWidget());
        $outer->add($inner = new ContainerWidget());
        $inner->add(new TextWidget('Nested')->addStyleClass('title'));
        $inner->add(new TextWidget('Secret')->addStyleClass('secret'));
        $tui->addStyleSheet(new StyleSheet(['.secret' => new Style(hidden: true)]));

        $tui->start();
        $tui->processRender();
        $this->assertStringNotContainsString("\x1b[1m", $terminal->getOutput());
        $this->assertStringNotContainsString('Secret', $terminal->getOutput());
        $terminal->clearOutput();

        $tui->addStyleSheet(new StyleSheet([
            '.title' => new Style()->withBold(),
            '.secret' => new Style(hidden: false),
        ]));
        $tui->processRender();

        $this->assertMatchesRegularExpression('/\x1b\[1mTop/', $terminal->getOutput());
        $this->assertMatchesRegularExpression('/\x1b\[1mNested/', $terminal->getOutput());
        $this->assertStringContainsString('Secret', $terminal->getOutput());
    }

    public function testStyleSheetAddedWhileAWidgetIsDetachedIsAppliedOnceAttachedAgain()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($outer = new ContainerWidget());
        $outer->add($inner = new ContainerWidget());
        $inner->add(new TextWidget('Nested')->addStyleClass('title'));

        $tui->start();
        $tui->processRender();

        $tui->remove($outer);
        $tui->addStyleSheet(new StyleSheet(['.title' => new Style()->withBold()]));
        $tui->processRender();
        $terminal->clearOutput();

        $tui->add($outer);
        $tui->requestRender();
        $tui->processRender();

        $this->assertMatchesRegularExpression('/\x1b\[1mNested/', $terminal->getOutput());
    }

    public function testWidgetsAreNotRenderedAgainOnceAttachedAgainWithTheSameStyleSheet()
    {
        $widget = new class extends AbstractWidget {
            public int $renders = 0;

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return ['Unchanged'];
            }
        };
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($outer = new ContainerWidget());
        $outer->add($inner = new ContainerWidget());
        $inner->add($widget);
        $tui->addStyleSheet(new StyleSheet(['.title' => new Style()->withBold()]));

        $tui->start();
        $tui->processRender();
        $renders = $widget->renders;

        $tui->remove($outer);
        $tui->add($outer);
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame($renders, $widget->renders);
    }

    public function testTickInvalidationQueuesRenderWithoutExplicitRequest()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $text = new TextWidget('0');
        $ticks = 0;

        $tui->add($text);
        $tui->onTick(static function () use ($text, &$ticks): void {
            if (0 === $ticks) {
                $text->setText('1');
            }
            ++$ticks;
        });

        $tui->start();
        $tui->processRender();
        $terminal->clearOutput();

        $tui->tick();
        $this->assertSame('', $terminal->getOutput());

        $tui->tick();
        $this->assertStringContainsString('1', $terminal->getOutput());

        $tui->stop();
    }

    public function testOnTickReceivesDeltaTime()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $deltas = [];

        $tui->onTick(static function (TickEvent $event) use (&$deltas): void {
            $deltas[] = $event->getDeltaTime();
        });

        $tui->start();
        $tui->tick();
        usleep(2_000);
        $tui->tick();
        $tui->stop();

        $this->assertCount(2, $deltas);
        $this->assertSame(0.0, $deltas[0]);
        $this->assertGreaterThan(0.0, $deltas[1]);
    }

    public function testScheduledCallbacksRunAgainWhenAStoppedTuiStartsAgain()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $calls = 0;
        $tui->scheduleInterval(static function () use (&$calls): void {
            ++$calls;
        }, 0.001);
        $tui->start();
        $tui->stop();

        usleep(2_000);
        $tui->tick();
        $this->assertSame(0, $calls);

        $tui->start();
        usleep(2_000);
        $tui->tick();
        $this->assertSame(1, $calls);
    }

    public function testRenderAllLinesRespectWidth()
    {
        $renderer = new Renderer(new StyleSheet([':root' => new Style(gap: 1)]));

        $root = new ContainerWidget();
        $root->add(new TextWidget('Short'));
        $root->add(new TextWidget('This is a longer text that should wrap properly.')->setStyle(Style::padding([0, 1])));
        $root->add(new TextWidget('End'));

        $lines = $renderer->renderFrame($root, 40, 24)->toArray();

        foreach ($lines as $i => $line) {
            $width = AnsiUtils::visibleWidth($line);
            $this->assertLessThanOrEqual(
                40,
                $width,
                \sprintf('Line %d exceeds width: %d', $i, $width),
            );
        }
    }

    public function testSimulateInput()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $input = new InputWidget();
        $tui->add($input);
        $tui->setFocus($input);

        $tui->start();

        // Simulate typing
        $terminal->simulateInput('H');
        $terminal->simulateInput('i');

        $this->assertSame('Hi', $input->getValue());
    }

    public function testSimulateInputAfterStop()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $input = new InputWidget();
        $tui->add($input);
        $tui->setFocus($input);

        $tui->start();
        $terminal->simulateInput('A');
        $tui->stop();

        // After stop, simulateInput should be a no-op
        $terminal->simulateInput('B');

        $this->assertSame('A', $input->getValue());
    }

    public function testSimulateResize()
    {
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(terminal: $terminal);

        $tui->add(new TextWidget('Hello'));
        $tui->start();

        $this->assertSame(80, $terminal->getColumns());
        $this->assertSame(24, $terminal->getRows());

        // Simulate resize
        $terminal->simulateResize(120, 40);

        $this->assertSame(120, $terminal->getColumns());
        $this->assertSame(40, $terminal->getRows());
    }

    public function testDefaultRendersContentAtTop()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $tui->add(new TextWidget('Header'));
        $tui->start();
        $tui->processRender();

        $output = $terminal->getOutput();
        $lines = explode("\r\n", $output);
        $stripped = array_map(static fn (string $l) => AnsiUtils::stripAnsiCodes($l), $lines);

        // Content should start at the first line, not be pushed to the bottom
        $headerLineIndex = null;
        foreach ($stripped as $i => $line) {
            if (str_contains($line, 'Header')) {
                $headerLineIndex = $i;
                break;
            }
        }

        $this->assertSame(0, $headerLineIndex, 'Content should be on the first line by default (top-aligned)');
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function frameHeightProvider(): iterable
    {
        // [terminal rows, rendered lines]
        yield 'frame shorter than the screen' => [6, 3];
        yield 'frame one line short of the screen' => [6, 5];
        yield 'frame filling the screen' => [6, 6];
    }

    /**
     * stop() must leave the cursor on the line directly below the frame.
     * One line further leaves a blank line behind and, once the frame is
     * tall enough, scrolls the top of it off the screen.
     */
    #[DataProvider('frameHeightProvider')]
    public function testStopLeavesCursorOnTheLineBelowTheFrame(int $rows, int $lines)
    {
        $terminal = new VirtualTerminal(40, $rows);
        $tui = new Tui(terminal: $terminal);
        for ($i = 1; $i <= $lines; ++$i) {
            $tui->add(new TextWidget("line $i"));
        }

        $tui->start();
        $tui->processRender();
        $tui->stop();

        $screen = new ScreenBuffer(40, $rows);
        $screen->write($terminal->getOutput());
        // Stands in for the shell prompt printed once the process exits
        $screen->write('PROMPT');

        $screenLines = array_map(rtrim(...), explode("\n", $screen->getScreen()));

        // The frame and the prompt need $lines + 1 rows, so a frame filling the
        // screen legitimately scrolls by one line — but never by more than that
        $scrolled = max(0, $lines + 1 - $rows);

        for ($i = $scrolled + 1; $i <= $lines; ++$i) {
            $this->assertSame("line $i", $screenLines[$i - 1 - $scrolled]);
        }

        $this->assertSame('PROMPT', $screenLines[$lines - $scrolled], 'The prompt should follow the frame without a blank line in between');
    }

    #[DataProvider('restartProvider')]
    public function testStartAfterStopDrawsTheFrameBelowTheOutputPrintedInBetween(int $rows, int $lines)
    {
        $terminal = new VirtualTerminal(20, $rows);
        $screen = new ScreenBuffer(20, $rows);
        $tui = new Tui(null, $terminal);
        $frame = [];
        for ($i = 1; $i <= $lines; ++$i) {
            $tui->add($widget = new TextWidget($frame[] = "line $i"));
        }

        $tui->start();
        $tui->processRender();
        $tui->stop();
        $screen->write($terminal->consumeOutput());

        // Stands in for the program that was given the terminal
        $screen->write("output 1\r\noutput 2\r\n");

        $tui->start();
        $tui->processRender();
        $output = $terminal->consumeOutput();
        $screen->write($output);

        $expected = \array_slice([...$frame, 'output 1', 'output 2', ...$frame], -$rows);
        $this->assertSame($expected, \array_slice(array_map(rtrim(...), explode("\n", $screen->getScreen())), 0, \count($expected)));
        $this->assertStringNotContainsString("\x1b[2J", $output, 'The screen is not cleared.');
        $this->assertStringNotContainsString("\x1b[3J", $output, 'The scrollback is not cleared.');

        $widget->setText('changed');
        $tui->requestRender();
        $tui->processRender();
        $screen->write($terminal->consumeOutput());

        $expected[\count($expected) - 1] = 'changed';
        $this->assertSame($expected, \array_slice(array_map(rtrim(...), explode("\n", $screen->getScreen())), 0, \count($expected)));
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function restartProvider(): iterable
    {
        yield 'room for everything' => [12, 3];
        yield 'frame and output scroll' => [6, 3];
        yield 'frame as tall as the screen' => [4, 4];
    }

    public function testStartWithAnotherSizeDoesNotClearTheScreen()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $tui->add(new TextWidget('Hello'));
        $tui->start();
        $tui->processRender();
        $tui->stop();

        $terminal->simulateResize(20, 10);
        $terminal->clearOutput();

        $tui->start();
        $tui->processRender();

        $this->assertStringContainsString('Hello', $terminal->getOutput());
        $this->assertStringNotContainsString("\x1b[2J", $terminal->getOutput());
    }

    public function testStartStillClearsTheScreenWhenAForcedRenderWasPending()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $tui->add(new TextWidget('Hello'));
        $tui->start();
        $tui->processRender();
        $tui->requestRender(true);
        $tui->stop();
        $terminal->clearOutput();

        $tui->start();
        $tui->processRender();

        $this->assertStringContainsString("\x1b[2J", $terminal->getOutput());
        $this->assertStringContainsString('Hello', $terminal->getOutput());
    }

    public function testStartReadsTheSizeOnceTheTerminalIsStarted()
    {
        $previous = [];
        foreach (['TERMUX_VERSION', 'TMUX', 'STY', 'ZELLIJ'] as $name) {
            $previous[$name] = getenv($name);
            putenv($name);
        }
        putenv('TERMUX_VERSION=0.118');

        try {
            $started = false;
            $rows = 20;
            $onResize = null;
            $output = '';
            $terminal = $this->createStub(TerminalInterface::class);
            $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
            $terminal->method('start')->willReturnCallback(static function (callable $onInput, callable $resize) use (&$started, &$onResize) {
                $started = true;
                $onResize = $resize;
            });
            // A size cached before start() and read again once the terminal is started
            $terminal->method('getColumns')->willReturnCallback(static function () use (&$started) {
                return $started ? 40 : 80;
            });
            $terminal->method('getRows')->willReturnCallback(static function () use (&$rows) {
                return $rows;
            });
            $terminal->method('write')->willReturnCallback(static function (string $data) use (&$output) {
                $output .= $data;
            });

            $tui = new Tui(null, $terminal);
            $tui->add(new TextWidget(implode("\n", range(1, 30))));
            $tui->start();
            $tui->processRender();
            $output = '';

            $rows = 12;
            $onResize();
            $tui->processRender();

            $this->assertStringNotContainsString("\x1b[2J", $output, 'Only the height changed since the terminal was started.');
        } finally {
            foreach ($previous as $name => $value) {
                putenv(false === $value ? $name : $name.'='.$value);
            }
        }
    }

    public function testSimulateResizeTriggersRender()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $tui->add(new TextWidget('Hello'));
        $tui->start();
        $tui->processRender();

        // Clear output to detect new render
        $terminal->clearOutput();

        // Simulate resize - should trigger render request
        $terminal->simulateResize(60, 20);
        $tui->processRender();

        $this->assertStringContainsString('Hello', $terminal->getOutput());
    }

    public function testSameSizeResizeRepaintsTheFullScreen()
    {
        // Multiplexers send SIGWINCH on reattach even at an unchanged size;
        // the new terminal is blank, so diff-only rendering would show nothing
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $tui->add(new TextWidget('Hello'));
        $tui->start();
        $tui->processRender();

        $terminal->clearOutput();

        $terminal->simulateResize(40, 10);
        $tui->processRender();

        $this->assertStringContainsString('Hello', $terminal->getOutput());
    }

    #[DataProvider('pendingRepaintProvider')]
    public function testStopLeavesCursorOnTheLineBelowTheFrameWhenARepaintIsPending(\Closure $requestRepaint)
    {
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $tui->add(new TextWidget('one'));
        $tui->add(new InputWidget());
        $tui->add(new TextWidget('three'));

        $tui->start();
        $tui->processRender();
        $requestRepaint($tui, $terminal);
        $tui->stop();

        $screen = new ScreenBuffer(20, 10);
        $screen->write($terminal->getOutput());
        $screen->write('PROMPT');

        $this->assertSame(['one', '>', 'three', 'PROMPT'], \array_slice(array_map(rtrim(...), explode("\n", $screen->getScreen())), 0, 4));
    }

    /**
     * @return iterable<string, array{\Closure(Tui, VirtualTerminal): void}>
     */
    public static function pendingRepaintProvider(): iterable
    {
        yield 'forced render' => [static fn (Tui $tui) => $tui->requestRender(true)];
        yield 'scroll offset' => [static fn (Tui $tui) => $tui->setScrollOffset(1)];
        yield 'resize' => [static fn (Tui $tui, VirtualTerminal $terminal) => $terminal->simulateResize(20, 10)];
    }

    #[DataProvider('pendingRepaintProvider')]
    public function testStopRightAfterARestartDoesNotMoveTheCursor(\Closure $requestRepaint)
    {
        $terminal = new VirtualTerminal(20, 10);
        $tui = new Tui(null, $terminal);
        $tui->add(new TextWidget('one'));
        $tui->add(new InputWidget());
        $tui->add(new TextWidget('three'));

        $tui->start();
        $tui->processRender();
        $requestRepaint($tui, $terminal);
        $tui->stop();
        $tui->start();
        $terminal->clearOutput();
        $tui->stop();

        $this->assertSame("\x1b[0 q\x1b[?25h", $terminal->getOutput());
    }

    public function testRestartDrawsOnlyTheRowsThatWereOnScreenBelowTheInterveningOutput()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add((new TextWidget("A\nB\nC\nD\nE"))->finalize());
        $tui->add(new TextWidget('footer'));
        $tui->start();
        $tui->processRender();
        $tui->stop();
        $screen->write("output\r\n");

        $tui->start();
        $tui->processRender();

        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'footer', 'output'], $screen->getScrollback());
        $this->assertSame(['C', 'D', 'E', 'footer'], array_map('rtrim', $screen->getLines()));
    }

    #[TestWith([4, 8])]
    #[TestWith([8, 4])]
    public function testRestartWritesTheWholeFrameBelowInterveningOutputWhenTheHeightChanged(int $rows, int $newRows)
    {
        $screen = new ScreenBuffer(40, $rows);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturnCallback(static function () use (&$rows): int { return $rows; });
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use (&$screen): void {
            $screen->write($data);
        });
        $tui = new Tui(null, $terminal, null, null, null, null, true);
        $tui->add((new ContainerWidget())->expandVertically(true)->add(new TextWidget('X')));
        $tui->add((new TextWidget("A\nB\nC\nD\nE"))->finalize());
        $tui->add(new TextWidget('footer'));
        $tui->start();
        $tui->processRender();
        $tui->stop();

        $rows = $newRows;
        $screen = new ScreenBuffer(40, $rows);
        $screen->write("output\r\n");
        $tui->start();
        $tui->processRender();

        // The expanded container gains a blank row at height 8, shifting every committed row below it.
        $frame = 8 === $rows ? ['X', '', 'A', 'B', 'C', 'D', 'E', 'footer'] : ['X', 'A', 'B', 'C', 'D', 'E', 'footer'];
        $this->assertSame(['output', ...$frame], array_map('rtrim', [...$screen->getScrollback(), ...$screen->getLines()]));
    }

    public function testAddingAStyleSheetReplaysTheCommittedRows()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        foreach (['T1', 'T2', 'T3', 'T4', 'T5'] as $text) {
            $tui->add((new TextWidget($text))->addStyleClass('message')->finalize());
        }
        $tui->start();
        $tui->processRender();

        $tui->addStyleSheet(new StyleSheet(['.message' => new Style()->withPadding([1, 0, 0, 0])]));
        $tui->processRender();

        $this->assertSame(['', 'T1', '', 'T2', '', 'T3', '', 'T4', '', 'T5'], array_map('rtrim', [...$screen->getScrollback(), ...$screen->getLines()]));
    }

    public static function styleSheetAddedBeforeTheFirstFrameProvider(): iterable
    {
        yield 'before start' => [static function (Tui $tui, StyleSheet $styleSheet): void {
            $tui->addStyleSheet($styleSheet);
            $tui->start();
        }];

        yield 'after start' => [static function (Tui $tui, StyleSheet $styleSheet): void {
            $tui->start();
            $tui->addStyleSheet($styleSheet);
        }];
    }

    #[DataProvider('styleSheetAddedBeforeTheFirstFrameProvider')]
    public function testAddingAStyleSheetBeforeTheFirstFrameKeepsTheUserScrollback(\Closure $addStyleSheet)
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $screen->write("user 1\r\nuser 2\r\nuser 3\r\nuser 4\r\nuser 5\r\n\x1b[H");
        foreach (['T1', 'T2', 'T3', 'T4', 'T5'] as $text) {
            $tui->add((new TextWidget($text))->addStyleClass('message')->finalize());
        }
        $addStyleSheet($tui, new StyleSheet(['.message' => new Style()->withPadding([1, 0, 0, 0])]));
        $tui->processRender();

        $this->assertSame(['user 1', 'user 2', '', 'T1', '', 'T2', '', 'T3'], array_map('rtrim', $screen->getScrollback()));
        $this->assertSame(['', 'T4', '', 'T5'], array_map('rtrim', $screen->getLines()));
    }

    public function testAForcedRenderBeforeTheFirstFrameStillClearsTheUserScrollback()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $screen->write("user 1\r\nuser 2\r\nuser 3\r\nuser 4\r\nuser 5\r\n\x1b[H");
        foreach (['T1', 'T2', 'T3', 'T4', 'T5'] as $text) {
            $tui->add((new TextWidget($text))->addStyleClass('message')->finalize());
        }
        $tui->requestRender(true);
        $tui->addStyleSheet(new StyleSheet(['.message' => new Style()->withPadding([1, 0, 0, 0])]));
        $tui->start();
        $tui->processRender();

        $this->assertSame(['', 'T1', '', 'T2', '', 'T3'], array_map('rtrim', $screen->getScrollback()));
        $this->assertSame(['', 'T4', '', 'T5'], array_map('rtrim', $screen->getLines()));
    }

    public function testStopWithAFullRepaintPendingIgnoresRowsRetainedToEraseThePopup()
    {
        [$tui, $screen] = $this->createScreenTui(4);
        $tui->add((new TextWidget('final'))->finalize());
        $tui->add($popup = (new TextWidget("one\ntwo"))->transient());
        $tui->start();
        $tui->processRender();
        $tui->remove($popup);
        $tui->requestRender();
        $tui->processRender();
        $tui->requestRender(true);
        $tui->stop();
        $screen->write('PROMPT');

        $this->assertSame(['final', 'PROMPT', '', ''], array_map('rtrim', $screen->getLines()));
    }

    public function testSameSizeResizeKeepsAShortFrameThatEndsOnTheLastRow()
    {
        [$tui, $screen, $resize] = $this->createResizingTui(6);
        $screen->write("shell 1\r\nshell 2\r\nshell 3\r\n");
        $tui->add((new TextWidget('m1'))->finalize());
        $tui->add($editor = new TextWidget('editor'));
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();

        $resize(40, 6);
        $this->assertSame(['shell 1', 'shell 2', 'shell 3', 'm1', 'editor', 'footer'], array_map('rtrim', $screen->getLines()));

        $editor->setText('edited');
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['shell 1', 'shell 2', 'shell 3', 'm1', 'edited', 'footer'], array_map('rtrim', $screen->getLines()));
    }

    public function testSameSizeResizeRepaintsTheScreenWithoutReplayingCommittedRows()
    {
        [$tui, $screen, $resize] = $this->createResizingTui(4);
        for ($i = 1; $i <= 6; ++$i) {
            $tui->add((new TextWidget("m$i"))->finalize());
        }
        $tui->add(new TextWidget('footer'));
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame(['m1', 'm2', 'm3'], $screen->getScrollback());
        $this->assertSame(['m4', 'm5', 'm6', 'footer'], array_map('rtrim', $screen->getLines()));

        // Nothing moved, so the rows on screen are written again where they are and the scrollback is left alone
        $written = $resize(40, 4);
        $this->assertStringNotContainsString("\x1b[2J", $written);
        $this->assertStringNotContainsString("\x1b[3J", $written);
        $this->assertStringContainsString('m4', $written);
        $this->assertStringContainsString('footer', $written);
        $this->assertSame(['m1', 'm2', 'm3'], $screen->getScrollback());
        $this->assertSame(['m4', 'm5', 'm6', 'footer'], array_map('rtrim', $screen->getLines()));

        // A real size change still replays
        $this->assertStringContainsString("\x1b[2J\x1b[3J\x1b[H", $resize(30, 4));
        $this->assertStringContainsString("\x1b[2J\x1b[3J\x1b[H", $resize(40, 5));
    }

    #[DataProvider('framesOnAnUntrustedScreen')]
    public function testSameSizeResizeErasesWhatLiesBelowTheFrame(int $messages, int $junkFromRow, array $frame)
    {
        [$tui, $screen, $resize] = $this->createResizingTui(12);
        for ($i = 1; $i <= $messages; ++$i) {
            $tui->add((new TextWidget("m$i"))->finalize());
        }
        if ($messages > 0) {
            $tui->add(new TextWidget('editor'));
            $tui->add(new TextWidget('footer'));
        }
        $tui->requestRender();
        $tui->processRender();

        // The screen cannot be trusted: something else wrote over it and put the cursor back where the TUI keeps it
        $junk = '';
        for ($row = $junkFromRow; $row <= 12; ++$row) {
            $junk .= "\x1b[{$row};1Hjunk row {$row}";
        }
        $screen->write($junk."\x1b[".max(1, \count($frame)).';1H');
        $this->assertStringContainsString('junk row', implode("\n", $screen->getLines()));

        $written = $resize(40, 12);
        $this->assertStringNotContainsString("\x1b[3J", $written);
        $this->assertSame([], $screen->getScrollback());
        $this->assertSame(array_pad($frame, 12, ''), array_map('rtrim', $screen->getLines()));
    }

    public static function framesOnAnUntrustedScreen(): iterable
    {
        yield 'frame shorter than the screen' => [3, 6, ['m1', 'm2', 'm3', 'editor', 'footer']];
        yield 'frame as high as the screen' => [10, 1, ['m1', 'm2', 'm3', 'm4', 'm5', 'm6', 'm7', 'm8', 'm9', 'm10', 'editor', 'footer']];
        yield 'empty frame' => [0, 1, []];
    }

    public function testInputEventCanConsumeGlobalInputBeforeFocusedWidget()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $input = new InputWidget();
        $tui->add($input);
        $tui->setFocus($input);

        $called = false;
        $globalKeys = new Keybindings(['quit' => [Key::ctrl('c')]]);
        $tui->addListener(static function (InputEvent $event) use (&$called, $globalKeys): void {
            if ($globalKeys->matches($event->getData(), 'quit')) {
                $called = true;
                $event->stopPropagation();
            }
        });

        $tui->handleInput("\x03");

        $this->assertTrue($called);
        $this->assertSame('', $input->getValue());
    }

    public function testInputEventCanPassThroughToFocusedWidget()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $input = new InputWidget();
        $tui->add($input);
        $tui->setFocus($input);

        $globalKeys = new Keybindings(['quit' => [Key::ctrl('c')]]);
        $tui->addListener(static function (InputEvent $event) use ($globalKeys): void {
            if ($globalKeys->matches($event->getData(), 'quit')) {
                $event->stopPropagation();
            }
        });

        $tui->handleInput('a');

        $this->assertSame('a', $input->getValue());
    }

    public function testInputEventCanConsumeKittyCtrlCSequence()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $input = new InputWidget();
        $tui->add($input);
        $tui->setFocus($input);

        $called = false;
        $globalKeys = new Keybindings(['quit' => [Key::ctrl('c')]]);
        $tui->addListener(static function (InputEvent $event) use (&$called, $globalKeys): void {
            if ($globalKeys->matches($event->getData(), 'quit')) {
                $called = true;
                $event->stopPropagation();
            }
        });

        $tui->handleInput("\x1b[99;5u");

        $this->assertTrue($called);
        $this->assertSame('', $input->getValue());
    }

    public function testEscapeKeyIsDispatchedViaSimulateInput()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $received = null;
        $tui->addListener(static function (InputEvent $event) use (&$received): void {
            $received = $event->getData();
        });

        $tui->start();
        $terminal->simulateInput("\x1b");

        $this->assertSame("\x1b", $received);
        $tui->stop();
    }

    public function testStopFromInputEventListenerDoesNotCrash()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $keys = new Keybindings(['quit' => [Key::UP]]);
        $tui->addListener(static function (InputEvent $event) use ($tui, $keys): void {
            if ($keys->matches($event->getData(), 'quit')) {
                $tui->stop();
            }
        });

        $tui->start();
        $this->assertTrue($tui->isRunning());

        // Arrow Up is a multi-byte sequence dispatched during process().
        // stop() sets stdinBuffer to null; the nullsafe flush() must not crash.
        $terminal->simulateInput("\x1b[A");

        $this->assertFalse($tui->isRunning());
    }

    #[DataProvider('stopProvider')]
    public function testNothingIsDrawnOnceStopped(\Closure $run)
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $tui->add($widget = new TextWidget('before'));
        $tui->start();
        $tui->processRender();
        $terminal->clearOutput();

        $run($tui, $terminal, static function () use ($tui, $widget): void {
            $widget->setText('after');
            $tui->requestRender();
            $tui->stop();
        });
        $tui->tick();

        $this->assertFalse($tui->isRunning());
        $this->assertStringNotContainsString('after', $terminal->getOutput());
        $this->assertStringEndsWith("\x1b[?25h", $terminal->getOutput(), 'The cursor is left visible.');
    }

    /**
     * @return iterable<string, array{\Closure(Tui, VirtualTerminal, \Closure(): void): void}>
     */
    public static function stopProvider(): iterable
    {
        yield 'from a scheduled callback' => [static function (Tui $tui, VirtualTerminal $terminal, \Closure $stop): void {
            $tui->scheduleInterval($stop, 0.001);
            usleep(50_000); // On Windows, usleep() can return about 15 ms early
            $tui->tick();
        }];
        yield 'from a tick listener' => [static function (Tui $tui, VirtualTerminal $terminal, \Closure $stop): void {
            $tui->onTick(static function () use ($stop): void { $stop(); });
            $tui->tick();
        }];
        yield 'from an input listener' => [static function (Tui $tui, VirtualTerminal $terminal, \Closure $stop): void {
            $tui->addListener(static function (InputEvent $event) use ($stop): void { $stop(); });
            $terminal->simulateInput('q');
        }];
        yield 'between ticks' => [static function (Tui $tui, VirtualTerminal $terminal, \Closure $stop): void { $stop(); }];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testNothingIsDrawnWhenAWidgetStopsTheTuiWhileRendering(bool $committedRegions)
    {
        if ($committedRegions) {
            [$tui, $screen] = $this->createScreenTui(10);
        } else {
            $terminal = new VirtualTerminal(40, 10);
            $tui = new Tui(null, $terminal);
        }
        $tui->add(new class extends AbstractWidget {
            public function beforeRender(): void
            {
                $this->getContext()?->stop();
            }

            public function render(RenderContext $context): array
            {
                return ['drawn'];
            }
        });
        $tui->start();
        $tui->processRender();

        $this->assertFalse($tui->isRunning());
        if ($committedRegions) {
            $this->assertSame('', trim($screen->getScreen()));

            return;
        }
        $this->assertStringNotContainsString('drawn', $terminal->getOutput());
        $this->assertStringEndsWith("\x1b[?25h", $terminal->getOutput(), 'The cursor is left visible.');
    }

    public function testWidgetsAreNotRenderedOnceStopped()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $tui->add($widget = new class extends AbstractWidget {
            public int $renders = 0;

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return ['drawn'];
            }
        });
        $tui->start();
        $tui->processRender();
        $renders = $widget->renders;
        $tui->stop();

        $widget->invalidate();
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame($renders, $widget->renders);
    }

    public function testARenderRequestedWhileStoppedIsDrawnOnStart()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $tui->add($widget = new TextWidget('before'));
        $tui->start();
        $tui->processRender();
        $tui->stop();

        $widget->setText('after');
        $tui->requestRender();
        $tui->processRender();
        $this->assertStringNotContainsString('after', $terminal->getOutput());

        $tui->start();
        $tui->processRender();
        $this->assertStringContainsString('after', $terminal->getOutput());
    }

    public function testAWidgetInvalidatedWhileItRendersIsRenderedAgain()
    {
        $widget = new class extends AbstractWidget {
            public bool $loaded = false;

            public function render(RenderContext $context): array
            {
                if ($this->loaded) {
                    return ['loaded'];
                }

                $this->loaded = true;
                $this->invalidate();

                return ['loading'];
            }
        };
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($row = new ContainerWidget()->setStyle(new Style(direction: Direction::Horizontal)));
        $row->add($column = new ContainerWidget());
        $column->add($widget);

        $tui->start();
        $tui->tick();
        $tui->tick();

        $this->assertStringContainsString('loaded', $terminal->getOutput());
        $terminal->clearOutput();

        $tui->requestRender(true);
        $tui->tick();

        $this->assertStringContainsString('loaded', $terminal->getOutput());
        $this->assertStringNotContainsString('loading', $terminal->getOutput());
    }

    public function testAWidgetInvalidatedBeforeItRendersIsNotRenderedForever()
    {
        $widget = new class extends AbstractWidget {
            public int $renders = 0;
            private string $title = '';

            public function beforeRender(): void
            {
                $this->title = 'title';
                $this->invalidate();
            }

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return [$this->title];
            }
        };
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($row = new ContainerWidget()->setStyle(new Style(direction: Direction::Horizontal)));
        // Measured, then rendered
        $row->add($widget->setStyle(new Style(flex: 0)));

        $tui->start();
        $tui->tick();
        $tui->tick();
        $this->assertStringContainsString('title', $terminal->getOutput());

        $renders = $widget->renders;
        $tui->tick();
        $tui->tick();

        $this->assertSame($renders, $widget->renders);
    }

    public function testAWidgetUpdatingASiblingBeforeItRendersIsNotRenderedForever()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($status = new TextWidget('status'));
        $tui->add($widget = new class($status) extends AbstractWidget {
            public int $syncs = 0;

            public function __construct(private TextWidget $status)
            {
            }

            public function beforeRender(): void
            {
                ++$this->syncs;
                $this->status->invalidate();
            }

            public function render(RenderContext $context): array
            {
                return ['widget'];
            }
        });

        $tui->start();
        $tui->tick();
        $tui->tick();
        $syncs = $widget->syncs;
        $tui->tick();
        $tui->tick();

        $this->assertSame($syncs, $widget->syncs);
    }

    public function testAWidgetRemovingItselfBeforeItRendersIsNotDrawnAgain()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($row = new ContainerWidget()->setStyle(new Style(direction: Direction::Horizontal)));
        $row->add(new class extends AbstractWidget {
            public function beforeRender(): void
            {
                $this->getParent()?->remove($this);
            }

            public function render(RenderContext $context): array
            {
                return ['toast'];
            }
        });
        $row->add(new TextWidget('text'));

        $tui->start();
        $tui->tick();
        $tui->tick();
        $terminal->clearOutput();
        $tui->requestRender(true);
        $tui->tick();

        $this->assertStringContainsString('text', $terminal->getOutput());
        $this->assertStringNotContainsString('toast', $terminal->getOutput());
    }

    #[DataProvider('provideTextWidgets')]
    public function testAWidgetSettingTheSameTextOnAChildWhileItRendersIsNotRenderedForever(TextWidget|MarkdownWidget $child)
    {
        $widget = new class($child) extends AbstractWidget implements ParentInterface {
            public int $renders = 0;

            public function __construct(
                private TextWidget|MarkdownWidget $title,
            ) {
            }

            public function all(): array
            {
                return [$this->title];
            }

            public function render(RenderContext $context): array
            {
                ++$this->renders;
                $this->title->setText('title');

                return $this->getContext()->renderWidget($this->title, $context);
            }
        };
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);
        $tui->add($widget);

        $tui->start();
        $tui->tick();
        $tui->tick();
        $tui->tick();
        $this->assertStringContainsString('title', $terminal->getOutput());

        $renders = $widget->renders;
        $tui->tick();
        $tui->tick();

        $this->assertSame($renders, $widget->renders);
    }

    /**
     * @return iterable<string, array{TextWidget|MarkdownWidget}>
     */
    public static function provideTextWidgets(): iterable
    {
        yield 'text' => [new TextWidget('')];
        yield 'markdown' => [new MarkdownWidget('')];
    }

    public function testGetById()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $text = new TextWidget('Hello');
        $text->setId('greeting');
        $tui->add($text);

        $found = $tui->getById('greeting');
        $this->assertSame($text, $found);
    }

    public function testGetByIdThrowsWhenNotFound()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('No widget found with id "missing"');

        $tui->getById('missing');
    }

    public function testGetByIdFindsNestedWidget()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $container = new ContainerWidget();
        $inner = new TextWidget('Deep');
        $inner->setId('deep');
        $container->add($inner);
        $tui->add($container);

        $found = $tui->getById('deep');
        $this->assertSame($inner, $found);
    }

    public function testOnInfersEventClassFromClosureTypeHint()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $received = null;
        $tui->addListener(static function (InputEvent $event) use (&$received): void {
            $received = $event->getData();
        });

        $tui->start();
        $terminal->simulateInput('x');

        $this->assertSame('x', $received);
        $tui->stop();
    }

    public function testOnInfersEventClassWithPriority()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $order = [];
        $tui->addListener(static function (InputEvent $event) use (&$order): void {
            $order[] = 'low';
        });
        $tui->addListener(static function (InputEvent $event) use (&$order): void {
            $order[] = 'high';
        }, 10);

        $tui->start();
        $terminal->simulateInput('a');

        $this->assertSame(['high', 'low'], $order);
        $tui->stop();
    }

    public function testOnThrowsWhenEventClassCannotBeInferred()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot infer the event class');

        $tui->addListener(static function ($event): void {});
    }

    public function testOnThrowsWhenTypeHintIsNotAClass()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Cannot infer the event class');

        $tui->addListener(static function (int $event): void {});
    }

    public function testOnWorksWithInvokableObject()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(terminal: $terminal);

        $received = null;
        $listener = new class($received) {
            public function __construct(private mixed &$received)
            {
            }

            public function __invoke(InputEvent $event): void
            {
                $this->received = $event->getData();
            }
        };

        $tui->addListener($listener);

        $tui->start();
        $terminal->simulateInput('z');

        $this->assertSame('z', $received);
        $tui->stop();
    }

    public function testExpandedSelectListOverflowKeepsSelectedArrowVisible()
    {
        $terminal = new VirtualTerminal(40, 8);
        $tui = new Tui(terminal: $terminal);
        $tui->add(new TextWidget('heading1'));
        $tui->add((new SelectListWidget([
            ['value' => 'a', 'label' => str_repeat('word ', 50)],
            ['value' => 'b', 'label' => 'another option'],
        ], maxVisible: 5))->expandVertically(true));
        $tui->add(new TextWidget('footer1'));

        try {
            $tui->start();
            $tui->processRender();

            $screen = new ScreenBuffer(40, 8);
            $screen->write($terminal->getOutput());
            $visible = array_map(rtrim(...), explode("\n", $screen->getScreen()));

            $this->assertTrue(
                (bool) array_filter($visible, static fn (string $line): bool => str_contains($line, '→')),
                'The selected arrow must remain visible on the rendered screen.',
            );
            $this->assertTrue(
                (bool) array_filter($visible, static fn (string $line): bool => str_contains($line, 'heading1')),
                'The heading must remain visible on the rendered screen.',
            );
            $this->assertTrue(
                (bool) array_filter($visible, static fn (string $line): bool => str_contains($line, 'footer1')),
                'The footer must remain visible on the rendered screen.',
            );
        } finally {
            $tui->stop();
        }
    }

    public function testExpandedSelectListContainerKeepsSelectedArrowVisible()
    {
        $terminal = new VirtualTerminal(40, 8);
        $tui = new Tui(terminal: $terminal);
        $tui->add(new TextWidget('heading1'));
        $wrap = (new ContainerWidget())->expandVertically(true);
        $wrap->add(new SelectListWidget([
            ['value' => 'a', 'label' => str_repeat('word ', 50)],
            ['value' => 'b', 'label' => 'another option'],
        ], maxVisible: 5));
        $tui->add($wrap);
        $tui->add(new TextWidget('footer1'));

        try {
            $tui->start();
            $tui->processRender();

            $screen = new ScreenBuffer(40, 8);
            $screen->write($terminal->getOutput());
            $visible = array_map(rtrim(...), explode("\n", $screen->getScreen()));

            $this->assertTrue(
                (bool) array_filter($visible, static fn (string $line): bool => str_contains($line, '→')),
                'An expanding container around the list keeps the selected arrow visible.',
            );
            $this->assertTrue(
                (bool) array_filter($visible, static fn (string $line): bool => str_contains($line, 'heading1')),
                'An expanding container around the list keeps the heading visible.',
            );
            $this->assertTrue(
                (bool) array_filter($visible, static fn (string $line): bool => str_contains($line, 'footer1')),
                'An expanding container around the list keeps the footer visible.',
            );
        } finally {
            $tui->stop();
        }
    }

    #[DataProvider('termuxResizeProvider')]
    public function testResizeRepaintsTheWholeScreenUnlessOnlyTheHeightChangedInTermux(?string $termuxVersion, ?string $multiplexer, int $columns, int $rows, bool $repaints)
    {
        $previous = [];
        foreach (['TERMUX_VERSION', 'TMUX', 'STY', 'ZELLIJ'] as $name) {
            $previous[$name] = getenv($name);
            putenv($name);
        }
        if (null !== $termuxVersion) {
            putenv('TERMUX_VERSION='.$termuxVersion);
        }
        if (null !== $multiplexer) {
            putenv($multiplexer);
        }

        try {
            $terminal = new VirtualTerminal(40, 20);
            $tui = new Tui(null, $terminal);
            $tui->add(new TextWidget(implode("\n", range(1, 30))));
            $tui->start();
            $tui->processRender();
            $terminal->clearOutput();

            $terminal->simulateResize($columns, $rows);
            $tui->processRender();

            $this->assertSame($repaints, str_contains($terminal->getOutput(), "\x1b[2J"));
        } finally {
            foreach ($previous as $name => $value) {
                putenv(false === $value ? $name : $name.'='.$value);
            }
        }
    }

    public static function termuxResizeProvider(): iterable
    {
        yield 'height change in Termux' => ['0.118', null, 40, 12, false];
        yield 'width change in Termux' => ['0.118', null, 30, 20, true];
        yield 'same size in Termux' => ['0.118', null, 40, 20, true];
        yield 'height change in tmux in Termux' => ['0.118', 'TMUX=/tmp/tmux-10123/default,1234,0', 40, 12, true];
        yield 'height change in GNU screen in Termux' => ['0.118', 'STY=1234.pts-0.localhost', 40, 12, true];
        yield 'height change in zellij in Termux' => ['0.118', 'ZELLIJ=0', 40, 12, true];
        yield 'height change elsewhere' => [null, null, 40, 12, true];
    }

    public function testSuspendGivesTheTerminalBackWhileTheCallbackRuns()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $tui->add($text = new TextWidget('Hello'));
        $during = $result = null;

        EventLoop::queue(static function () use ($tui, $terminal, $text, &$during, &$result): void {
            $tui->processRender();
            $terminal->consumeOutput();
            $result = $tui->suspend(static function () use ($tui, $terminal, $text, &$during): string {
                $during = $terminal->consumeOutput();
                $text->setText('World');
                $tui->processRender();
                $during .= $terminal->consumeOutput();

                return 'result';
            });
            EventLoop::delay(0.02, $tui->stop(...));
        });
        $tui->run();

        $this->assertSame('result', $result);
        $this->assertStringContainsString("\x1b[?25h", $during, 'The cursor is shown.');
        $this->assertStringNotContainsString('World', $during, 'Nothing is drawn while suspended.');
        $this->assertStringContainsString('World', $terminal->getOutput(), 'The TUI is drawn again before run() returns.');
    }

    public function testSuspendResumesAfterAnException()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $tui->add(new TextWidget('Hello'));
        $tui->start();
        $tui->processRender();

        try {
            $tui->suspend(static fn () => throw new \RuntimeException('Failed.'));
            $this->fail('The exception must propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Failed.', $e->getMessage());
        }

        $terminal->consumeOutput();
        $tui->processRender();
        $this->assertStringContainsString('Hello', $terminal->consumeOutput());
        $tui->stop();
    }

    public function testStopWhileSuspendedEndsRun()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        EventLoop::queue(static fn () => $tui->suspend(static function () use ($tui, $terminal): void {
            $terminal->clearOutput();
            $tui->suspend(static fn () => null);
            $tui->stop();
        }));
        $tui->run();

        $this->assertFalse($tui->isRunning());
        $this->assertSame('', $terminal->getOutput(), 'Neither the nested call nor the end takes the terminal again.');
    }

    public function testSuspendRunsTheCallbackWhenNotRunning()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);

        $this->assertSame('result', $tui->suspend(static fn (): string => 'result'));
        $this->assertFalse($tui->isRunning());
        $this->assertSame('', $terminal->getOutput());
    }

    public function testOverlappingSuspensionsGiveTheTerminalBackUntilTheLastEnds()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $tui->add(new TextWidget('Hello'));
        $wait = static function (float $seconds): void {
            $suspension = EventLoop::getSuspension();
            EventLoop::delay($seconds, static fn () => $suspension->resume());
            $suspension->suspend();
        };
        $during = null;
        EventLoop::queue(static fn () => $tui->suspend(static fn () => $wait(0.02)));
        EventLoop::queue(static function () use ($tui, $terminal, $wait, &$during): void {
            $tui->suspend(static function () use ($terminal, $wait, &$during): void {
                $terminal->clearOutput();
                $wait(0.06);
                $during = $terminal->consumeOutput();
            });
            EventLoop::delay(0.02, $tui->stop(...));
        });
        $tui->run();

        $this->assertSame('', $during);
        $this->assertStringContainsString('Hello', $terminal->getOutput());
    }

    #[RequiresFunction('pcntl_signal')]
    #[RequiresFunction('posix_kill')]
    public function testInterruptsDoNotEndTheProcessWhileSuspended()
    {
        [$output, $status] = $this->runFixture('interrupt_while_suspended.php');

        // The status can have one more bit, when the signal also dumps the core
        $this->assertSame(\SIGINT, $status & 0x7F, $output);
        $this->assertStringContainsString('[program ended by 2][suspended][resumed]', preg_replace('/\x1b\[[\d;?<>]*[a-zA-Z]|[\r\n]/', '', $output));
    }

    public function testATickCallbackDoesNotRunWhileSuspended()
    {
        $terminal = new VirtualTerminal(40, 10);
        $tui = new Tui(null, $terminal);
        $ticks = $before = $after = 0;
        $tui->onTick(static function () use (&$ticks): bool {
            ++$ticks;

            return true;
        });
        EventLoop::delay(0.03, static function () use ($tui, &$ticks, &$before, &$after): void {
            $tui->suspend(static function () use ($tui, &$ticks, &$before, &$after): void {
                $before = $ticks;
                $suspension = EventLoop::getSuspension();
                EventLoop::delay(0.03, static fn () => $tui->requestRender());
                EventLoop::delay(0.06, static fn () => $suspension->resume());
                $suspension->suspend();
                $after = $ticks;
            });
            EventLoop::delay(0.05, $tui->stop(...));
        });
        $tui->run();

        $this->assertGreaterThan(0, $before);
        $this->assertSame($before, $after, 'The loop can run in the callback, the TUI does not.');
        $this->assertGreaterThan($after, $ticks);
    }

    public function testExitDuringRunRestoresTheTerminal()
    {
        [$output, $status] = $this->runFixture('exit_during_run.php');

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString("\x1b[?2004h", $output, 'Bracketed paste was enabled.');

        [, $afterExit] = explode('[exit]', $output, 2) + [1 => ''];
        $this->assertStringContainsString("\x1b[?25h", $afterExit, 'The cursor is shown again.');
        $this->assertStringContainsString("\x1b[?2004l", $afterExit, 'Bracketed paste is disabled again.');
        $this->assertStringNotContainsString('[run returned]', $output);
    }

    public function testAFatalErrorRestoresTheTitle()
    {
        [$output, $status] = $this->runFixture('fatal_error_with_title.php');

        $this->assertSame(255, $status, $output);
        $this->assertStringContainsString("\x1b[22;0t\x1b]0;App\x07[fatal]", $output);
        [, $afterError] = explode('[fatal]', $output, 2);
        $this->assertStringContainsString('Allowed memory size', $afterError);
        $this->assertStringContainsString("\x1b[23;0t", $afterError);
    }

    public function testKeepsRunningOnceStdinIsGone()
    {
        $process = proc_open([\PHP_BINARY, __DIR__.'/Fixtures/run_with_stdin_at_eof.php'], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        fclose($pipes[0]);

        // Wait until the TUI runs, then give it time to poll STDIN once and to go idle
        $read = [$pipes[1]];
        $write = $except = null;
        stream_select($read, $write, $except, 10);
        fgets($pipes[1]);
        usleep(500_000);

        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
        }
        fclose($pipes[1]);
        stream_set_blocking($pipes[2], false);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertTrue($status['running'], \sprintf('The TUI ended while STDIN was gone (exit code %d, signal %d): %s', $status['exitcode'], $status['termsig'], $errors));
        $this->assertSame('', $errors);
    }

    #[RequiresFunction('pcntl_fork')]
    public function testExitOfAForkedChildDoesNotRestoreTheTerminal()
    {
        [$output, $status] = $this->runFixture('exit_during_run.php', 'fork');

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('[child exited]', $output);

        [, $whileParentRuns] = explode('[fork]', explode('[child exited]', $output, 2)[0], 2) + [1 => ''];
        $this->assertStringNotContainsString("\x1b[?25h", $whileParentRuns, 'The child leaves the terminal of its parent alone.');
        $this->assertStringNotContainsString("\x1b[?2004l", $whileParentRuns, 'The child leaves the terminal of its parent alone.');
    }

    #[DataProvider('provideTerminationSignals')]
    #[RequiresFunction('pcntl_signal')]
    #[RequiresFunction('posix_kill')]
    public function testATerminationSignalRestoresTheTerminal(int $signal, string $case)
    {
        [$output, $status] = $this->runFixture('signal_during_run.php', (string) $signal, $case);

        // The status has one more bit when the signal also dumps the core, like SIGQUIT
        $this->assertSame($signal, $status & 0x7F, $output);
        [, $afterSignal] = explode('[signal]', $output, 2) + [1 => ''];
        $this->assertStringContainsString("\x1b[?25h", $afterSignal, 'The cursor is shown again.');
        $this->assertStringContainsString("\x1b[?2004l", $afterSignal, 'Bracketed paste is disabled again.');
        $this->assertStringNotContainsString('[still busy]', $output);
    }

    public static function provideTerminationSignals(): iterable
    {
        yield 'SIGHUP' => [1, ''];
        yield 'SIGINT' => [2, ''];
        yield 'SIGQUIT' => [3, ''];
        yield 'SIGTERM' => [15, ''];
        yield 'SIGTERM while a callback does not return' => [15, 'busy'];
    }

    #[TestWith(['handled', '[signal][handled]'])]
    #[TestWith(['chained', '[signal][handled]'])]
    #[TestWith(['ignored', '[signal]'])]
    #[RequiresFunction('pcntl_signal')]
    #[RequiresFunction('posix_kill')]
    public function testATerminationSignalThatTheApplicationHandlesIsLeftToIt(string $case, string $expected)
    {
        [$output, $status] = $this->runFixture('signal_during_run.php', '15', $case);

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString($expected, $output);
        $this->assertStringEndsWith('[run returned]', $output);
    }

    #[RequiresFunction('pcntl_fork')]
    #[RequiresFunction('posix_kill')]
    public function testATerminationSignalInAForkedChildDoesNotRestoreTheTerminal()
    {
        [$output, $status] = $this->runFixture('signal_during_run.php', '15', 'fork');

        $this->assertSame(0, $status, $output);
        $this->assertStringContainsString('[fork][child ended by 15]', $output);
    }

    #[RequiresFunction('pcntl_signal')]
    #[RequiresFunction('posix_kill')]
    public function testSignalHandlersAreRestoredOnStop()
    {
        [$output, $status] = $this->runFixture('signal_during_run.php', '15', 'stopped');

        $this->assertSame(15, $status, $output);
        $this->assertStringEndsWith('[signal][default handler]', $output);
    }

    public function testATuiStartedAndDroppedWithoutStoppingIsCollected()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 10));
        $tui->add(new TextWidget('Hello'));
        $tui->start();
        $reference = \WeakReference::create($tui);

        unset($tui);
        gc_collect_cycles();

        $this->assertNull($reference->get(), 'Neither the event loop nor the shutdown restore holds the TUI.');
    }

    /**
     * @return array{string, int}
     */
    private function runFixture(string $fixture, string ...$arguments): array
    {
        // stderr goes to stdout, so a full stderr pipe cannot block the child while stdout is read
        $process = proc_open([\PHP_BINARY, __DIR__.'/Fixtures/'.$fixture, ...$arguments], [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['redirect', 1],
        ], $pipes);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [$output, proc_close($process)];
    }

    private function createScreenTui(int $rows, bool $committedRegions = true): array
    {
        $screen = new ScreenBuffer(40, $rows);
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('getColumns')->willReturn(40);
        $terminal->method('getRows')->willReturn($rows);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback($screen->write(...));

        return [new Tui(null, $terminal, null, null, null, null, $committedRegions), $screen];
    }

    /**
     * A committed-regions Tui on a 40x$rows non-virtual terminal that reports resizes like Terminal does on SIGWINCH.
     * The Tui is started; the returned closure changes the size, delivers the signal, renders and returns the bytes of that frame.
     *
     * @return array{Tui, ScreenBuffer, callable(int $columns, int $rows): string}
     */
    private function createResizingTui(int $rows): array
    {
        $screen = new ScreenBuffer(40, $rows);
        $size = (object) ['columns' => 40, 'rows' => $rows];
        $written = '';
        $terminal = $this->createStub(TerminalInterface::class);
        $terminal->method('getEventDispatcher')->willReturn(new EventDispatcher());
        $terminal->method('getColumns')->willReturnCallback(static fn (): int => $size->columns);
        $terminal->method('getRows')->willReturnCallback(static fn (): int => $size->rows);
        $terminal->method('isVirtual')->willReturn(false);
        $terminal->method('write')->willReturnCallback(static function (string $data) use (&$written, $screen): void {
            $written .= $data;
            $screen->write($data);
        });
        $terminal->method('start')->willReturnCallback(static function (callable $onInput, callable $onResize) use (&$resize): void {
            $resize = $onResize;
        });
        $tui = new Tui(null, $terminal, null, null, null, null, true);
        $tui->start();

        return [$tui, $screen, static function (int $columns, int $rows) use ($tui, &$written, $size, &$resize): string {
            $size->columns = $columns;
            $size->rows = $rows;
            $written = '';
            $resize();
            $tui->processRender();

            return $written;
        }];
    }
}
