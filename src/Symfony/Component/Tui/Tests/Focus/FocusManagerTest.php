<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Focus;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Event\FocusEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tests\KeySequenceParser;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\EditorWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\Tui\Widget\WidgetContext;

class FocusManagerTest extends TestCase
{
    public function testFocusNavigation()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        $focusManager = $tui->getFocusManager();

        $first = new InputWidget();
        $second = new InputWidget();

        $focusManager->add($first)->add($second);

        $tui->setFocus($first);
        $this->assertSame($first, $tui->getFocus());

        $focusManager->focusNext();
        $this->assertSame($second, $tui->getFocus());

        $focusManager->focusPrevious();
        $this->assertSame($first, $tui->getFocus());
    }

    public function testHandleInputMovesFocus()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        $focusManager = $tui->getFocusManager();

        $first = new InputWidget();
        $second = new InputWidget();

        $focusManager->add($first)->add($second);
        $tui->setFocus($first);

        $tui->handleInput(KeySequenceParser::parseKeys('<F6>'));
        $this->assertSame($second, $tui->getFocus());

        $tui->handleInput(KeySequenceParser::parseKeys('<Shift+F6>'));
        $this->assertSame($first, $tui->getFocus());
    }

    public function testCustomFocusKeybindings()
    {
        $keybindings = new Keybindings([
            'focus_next' => [Key::TAB],
            'focus_previous' => ['shift+tab'],
        ]);
        $tui = new Tui(terminal: new VirtualTerminal(80, 24), keybindings: $keybindings);
        $focusManager = $tui->getFocusManager();

        $first = new InputWidget();
        $second = new InputWidget();

        $focusManager->add($first)->add($second);
        $tui->setFocus($first);

        // Default F6 should no longer work
        $tui->handleInput(KeySequenceParser::parseKeys('<F6>'));
        $this->assertSame($first, $tui->getFocus());

        // Custom Tab binding should work
        $tui->handleInput(KeySequenceParser::parseKeys('<Tab>'));
        $this->assertSame($second, $tui->getFocus());

        // Custom Shift+Tab binding should work
        $tui->handleInput(KeySequenceParser::parseKeys('<Shift+Tab>'));
        $this->assertSame($first, $tui->getFocus());
    }

    public function testFocusChangedEventProvidesPreviousWidget()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        $focusManager = $tui->getFocusManager();

        $first = new InputWidget();
        $second = new InputWidget();

        $focusManager->add($first)->add($second);

        $received = null;
        $tui->addListener(static function (FocusEvent $event) use (&$received): void {
            $received = $event;
        });

        $tui->setFocus($first);
        $tui->setFocus($second);

        /* @var FocusEvent $received */
        $this->assertSame($second, $received->getTarget());
        $this->assertSame($first, $received->getPrevious());
    }

    public function testFocusNavigationSkipsHiddenWidgets()
    {
        $tui = new Tui(new StyleSheet(['.gone' => new Style()->withHidden()]), new VirtualTerminal(80, 24));
        [$first, $byStyle, $byClass, $byParent, $last] = $inputs = $this->createInputs(5);
        $byStyle->setStyle(new Style()->withHidden());
        $byClass->addStyleClass('gone');
        $parent = new ContainerWidget();
        $parent->addStyleClass('gone');
        $parent->add(new ContainerWidget()->add($byParent));
        $tui->add($first)->add($byStyle)->add($byClass)->add($parent)->add($last);

        $this->assertSame($first, $tui->getFocus());

        $tui->handleInput(KeySequenceParser::parseKeys('<F6>'));
        $this->assertSame($last, $tui->getFocus());
        $tui->handleInput(KeySequenceParser::parseKeys('<F6>'));
        $this->assertSame($first, $tui->getFocus());
        $tui->handleInput(KeySequenceParser::parseKeys('<Shift+F6>'));
        $this->assertSame($last, $tui->getFocus());
        $tui->handleInput(KeySequenceParser::parseKeys('<Shift+F6>'));
        $this->assertSame($first, $tui->getFocus());

        $tui->handleInput('a');
        $this->assertSame(['a', '', '', '', ''], array_map(static fn (InputWidget $input) => $input->getValue(), $inputs));
    }

    public function testAutoFocusSkipsWidgetsHiddenWhenTheFrameIsRendered()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second, $third] = $this->createInputs(3);
        $first->setStyle(new Style()->withHidden());
        $tui->add($first)->add($second)->add($third);

        // Styles can also be set after the widgets were added
        $second->addStyleClass('gone');
        $tui->addStyleSheet(new StyleSheet(['.gone' => new Style()->withHidden()]));

        $this->renderFrame($tui);

        $this->assertSame($third, $tui->getFocus());
        $this->assertFalse($first->isFocused());
    }

    public function testAutoFocusKeepsTheFirstWidgetShownBeforeTheFrameIsRendered()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second] = $this->createInputs(2);
        $first->setStyle(new Style()->withHidden());
        $tui->add($first)->add($second);
        $first->setStyle(null);

        $tui->requestRender();
        $tui->processRender();

        $this->assertSame($first, $tui->getFocus());
    }

    public function testFocusMovesToAVisibleWidgetWhenTheFocusedOneIsRemoved()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second, $third] = $this->createInputs(3);
        $first->setStyle(new Style()->withHidden());
        $tui->add($first)->add($second)->add($third);
        $this->renderFrame($tui);
        $this->assertSame($second, $tui->getFocus());

        $tui->remove($second);
        $this->renderFrame($tui);
        $this->assertSame($third, $tui->getFocus());

        // Shown before the next frame, the first widget keeps the focus it gets
        $tui->remove($third)->add($third);
        $first->setStyle(null);
        $this->renderFrame($tui);
        $this->assertSame($first, $tui->getFocus());
    }

    public function testFocusMovesOnInTheSameFrameWhenTheFocusedWidgetBecomesHidden()
    {
        $terminal = new VirtualTerminal(20, 5);
        $tui = new Tui(new StyleSheet([InputWidget::class.':focus' => new Style()->withBold()]), $terminal);
        [$first, $second, $third] = $this->createInputs(3);
        $third->setValue('third');
        $tui->add($first)->add($parent = new ContainerWidget()->add($second))->add($third);
        $tui->setFocus($second);
        $tui->requestRender();
        $tui->processRender();
        $this->assertSame($second, $tui->getFocus());

        $events = [];
        $tui->addListener(static function (FocusEvent $event) use (&$events): void {
            $events[] = [$event->getPrevious(), $event->getTarget()];
        });
        $parent->setStyle(new Style()->withHidden());
        $terminal->clearOutput();
        $tui->requestRender();
        $tui->processRender();

        $this->assertSame($third, $tui->getFocus());
        $this->assertSame([[$second, $third]], $events);
        $this->assertStringContainsString("\x1b[1m", $terminal->getOutput());

        // Nothing is left to draw
        $terminal->clearOutput();
        $tui->processRender();
        $this->assertSame('', $terminal->getOutput());
    }

    public function testTheFocusStaysWhileAllWidgetsAreHidden()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second] = $this->createInputs(2);
        $form = new ContainerWidget()->add($first)->add($second);
        $tui->add($form)->setFocus($second);
        $this->renderFrame($tui);
        $form->setStyle(new Style()->withHidden());
        $this->renderFrame($tui);

        $tui->handleInput(KeySequenceParser::parseKeys('<F6>'));
        $tui->handleInput(KeySequenceParser::parseKeys('<Shift+F6>'));
        $this->assertSame($second, $tui->getFocus());

        // The application can still be cancelled
        $cancelled = false;
        $second->onCancel(static function () use (&$cancelled): void { $cancelled = true; });
        $tui->handleInput("\x03");
        $this->assertTrue($cancelled);

        $tui->add($visible = new InputWidget());
        $this->renderFrame($tui);
        $this->assertSame($visible, $tui->getFocus());
    }

    public function testExplicitFocusOnAHiddenWidgetIsKeptUntilItIsShownAndHiddenAgain()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second] = $this->createInputs(2);
        $second->setStyle($hidden = new Style()->withHidden());
        $tui->add($first)->add($second)->setFocus($second);

        foreach ([[$hidden, $second], [null, $second], [$hidden, $first]] as [$style, $expected]) {
            $second->setStyle($style);
            $this->renderFrame($tui);
            $this->assertSame($expected, $tui->getFocus());
        }
    }

    public function testExplicitFocusIsKeptOnAWidgetHiddenByABreakpoint()
    {
        $tui = new Tui(new StyleSheet()->addBreakpoint(80, '.side', new Style()->withHidden()), new VirtualTerminal(100, 24));
        [$first, $side] = $this->createInputs(2);
        $side->addStyleClass('side');
        $tui->add($first)->add($side)->setFocus($side);

        $this->renderFrame($tui);
        $this->assertSame($side, $tui->getFocus());
    }

    public function testFocusSetByAListenerOfTheAutomaticFocusIsKept()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $keys] = $this->createInputs(2);
        $keys->setStyle(new Style()->withHidden());
        $tui->addListener(static function (FocusEvent $event) use ($tui, $first, $keys): void {
            if ($first === $event->getTarget()) {
                $tui->setFocus($keys);
            }
        });
        $tui->add($first)->add($keys);

        $this->renderFrame($tui);
        $this->assertSame($keys, $tui->getFocus());
    }

    public function testFocusSkipsDisabledWidgets()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second, $third] = $this->createInputs(3);
        $tui->add($first->setDisabled())->add($second)->add($third);
        $this->renderFrame($tui);
        $this->assertSame($second, $tui->getFocus());

        foreach (['<F6>' => $third, '<Shift+F6>' => $second] as $key => $expected) {
            $tui->handleInput(KeySequenceParser::parseKeys($key));
            $this->assertSame($expected, $tui->getFocus());
            $tui->handleInput(KeySequenceParser::parseKeys($key));
            $this->assertSame($third === $expected ? $second : $third, $tui->getFocus());
            $tui->handleInput(KeySequenceParser::parseKeys($key));
            $this->assertSame($expected, $tui->getFocus());
        }

        $first->setDisabled(false);
        $tui->handleInput(KeySequenceParser::parseKeys('<Shift+F6>'));
        $this->assertSame($first, $tui->getFocus());
    }

    public function testFocusMovesOnWhenTheFocusedWidgetIsDisabled()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second, $third] = $this->createInputs(3);
        $tui->add($first)->add($second)->add($third)->setFocus($second);
        $second->setDisabled();

        // The keys typed before the next frame are lost, not given to another widget
        $tui->handleInput('a');
        $this->assertSame(['', '', ''], [$first->getValue(), $second->getValue(), $third->getValue()]);

        // Even with a focus asked by the application
        $this->renderFrame($tui);
        $this->assertSame($third, $tui->getFocus());
        $this->assertTrue($third->isFocused());

        $tui->setFocus($second);
        $this->renderFrame($tui);
        $this->assertSame($third, $tui->getFocus());
    }

    public function testTheOnlyWidgetGetsTheKeysAgainOnceEnabled()
    {
        $terminal = new VirtualTerminal(20, 5);
        $tui = new Tui(terminal: $terminal);
        $tui->add($input = new InputWidget());
        $this->renderFrame($tui);
        $terminal->clearOutput();

        $input->setDisabled();
        $this->renderFrame($tui);
        $tui->handleInput('a');
        $this->assertSame('', $input->getValue());
        $this->assertFalse($input->isFocused());
        $this->assertSame(['root', 'disabled'], new InputWidget()->setDisabled()->getStateFlags());
        $this->assertStringNotContainsString("\x1b[?25h", $terminal->getOutput());

        $input->setDisabled(false);
        $this->renderFrame($tui);
        $tui->handleInput('b');
        $this->assertSame('b', $input->getValue());
        $this->assertTrue($input->isFocused());
        $this->assertStringContainsString("\x1b[?25h", $terminal->getOutput());
    }

    public function testFocusReachesTheContentOfADisabledWidget()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        $tabs = new TabsWidget()->add($input = new InputWidget());
        $tui->add($tabs->setDisabled());
        $this->renderFrame($tui);

        $this->assertSame($input, $tui->getFocus());
        $this->assertFalse($input->isDisabled());
    }

    public function testEnteringATabSkipsItsDisabledWidgets()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second] = $this->createInputs(2);
        $tui->add($tabs = new TabsWidget()->add(new ContainerWidget()->add($first->setDisabled())->add($second)))->setFocus($tabs);
        $this->renderFrame($tui);
        $this->assertSame($tabs, $tui->getFocus());

        $tui->handleInput(KeySequenceParser::parseKeys('<Enter>'));
        $this->assertSame($second, $tui->getFocus());
    }

    public function testDisabledWidgetsHaveNoCursor()
    {
        foreach ([new InputWidget(), new EditorWidget(), new EditorWidget()->setPlaceholder('Hint')] as $widget) {
            $terminal = new VirtualTerminal(20, 10);
            $tui = new Tui(terminal: $terminal);
            $tui->add($widget);
            $this->renderFrame($tui);
            $this->assertStringContainsString("\x1b[?25h", $terminal->getOutput());

            $terminal->clearOutput();
            $widget->setDisabled();
            $this->renderFrame($tui);
            $this->assertStringContainsString("\x1b[?25l", $terminal->getOutput());
            $this->assertStringNotContainsString("\x1b[?25h", $terminal->getOutput());
        }
    }

    public function testFocusFollowsTheOrderOfTheScreen()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$a1, $a2, $b1, $b2] = $inputs = $this->createInputs(4);
        $tui->add($a = new ContainerWidget())->add($b = new ContainerWidget());
        $b->add($b1);
        $a->add($a1);
        $b->add(new ContainerWidget()->add($b2));
        $a->add($a2);

        $this->assertSame($b1, $tui->getFocus());
        $this->assertSame([$b1, $a1, $b2, $a2], $tui->getFocusManager()->all());
        $this->assertFocusOrder($inputs, $tui);
    }

    public function testFocusFollowsAMovedWidget()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second, $third] = $this->createInputs(3);
        $tui->add($first)->add($container = new ContainerWidget())->add($second)->add($third);
        $tui->remove($third);
        $container->add($third);

        $this->assertFocusOrder([$first, $third, $second], $tui);
    }

    public function testFocusGoesToAFocusableParentBeforeItsContent()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$inside, $after] = $this->createInputs(2);
        $tabs = new TabsWidget()->add($content = new ContainerWidget());
        $tui->add($tabs)->add($after);
        $content->add($inside);

        $this->assertFocusOrder([$tabs, $inside, $after], $tui);
    }

    public function testFocusReachesTheChildrenThatTheirParentDoesNotList()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$before, $first, $second, $after, $last] = $inputs = $this->createInputs(5);
        $composite = new class([$first, $second]) extends AbstractWidget {
            public function __construct(
                private array $widgets,
            ) {
            }

            public function render(RenderContext $context): array
            {
                return [];
            }

            protected function onAttach(WidgetContext $context): void
            {
                foreach ($this->widgets as $widget) {
                    $context->attachChild($this, $widget);
                }
            }
        };
        $tui->add($top = new ContainerWidget())->add($composite)->add($bottom = new ContainerWidget())->add($last);
        $top->add($before);
        $bottom->add($after);

        $this->assertFocusOrder($inputs, $tui);
    }

    public function testFocusMovesInTheOrderOfTheScreenWhenTheFocusedWidgetIsHidden()
    {
        $tui = new Tui(terminal: new VirtualTerminal(80, 24));
        [$first, $second, $third] = $this->createInputs(3);
        $tui->add($top = new ContainerWidget()->add($first))->add($third);
        $top->add($second);
        $this->renderFrame($tui);

        $first->setStyle(new Style()->withHidden());
        $this->renderFrame($tui);

        $this->assertSame($second, $tui->getFocus());
    }

    /**
     * @param list<AbstractWidget> $expected
     */
    private function assertFocusOrder(array $expected, Tui $tui): void
    {
        foreach (['<F6>' => [...$expected, $expected[0]], '<Shift+F6>' => [$expected[0], ...array_reverse($expected)]] as $key => $widgets) {
            $tui->setFocus(array_shift($widgets));
            foreach ($widgets as $i => $widget) {
                $tui->handleInput(KeySequenceParser::parseKeys($key));
                $this->assertSame($widget, $tui->getFocus(), \sprintf('%s number %d', $key, $i + 1));
            }
        }
    }

    private function renderFrame(Tui $tui): void
    {
        $tui->requestRender();
        $tui->processRender();
    }

    /**
     * @return list<InputWidget>
     */
    private function createInputs(int $count): array
    {
        return array_map(static fn () => new InputWidget(), range(1, $count));
    }
}
