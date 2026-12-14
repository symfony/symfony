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
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Event\TickEvent;
use Symfony\Component\Tui\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\TextWidget;

class TuiTest extends TestCase
{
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
}
