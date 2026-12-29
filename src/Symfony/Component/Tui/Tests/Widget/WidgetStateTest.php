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
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\TabsWidget;
use Symfony\Component\Tui\Widget\TextWidget;

class WidgetStateTest extends TestCase
{
    public function testStatesCanBeSetAndRemoved()
    {
        $widget = new TextWidget('a');
        $this->assertFalse($widget->hasState('error'));

        $this->assertSame($widget, $widget->setState('error'));
        $widget->setState('read-only');
        $this->assertTrue($widget->hasState('error'));
        $this->assertSame(['root', 'state(error)', 'state(read-only)'], $widget->getStateFlags());

        $widget->setState('error', false);
        $this->assertFalse($widget->hasState('error'));
        $this->assertSame(['root', 'state(read-only)'], $widget->getStateFlags());
    }

    public function testOnlyChangesInvalidateTheWidget()
    {
        $parent = new ContainerWidget()->add($widget = new TextWidget('a'));
        $changes = static function (string $state, bool $active) use ($parent, $widget): array {
            $before = [$parent->getRenderRevision(), $widget->getRenderRevision()];
            $widget->setState($state, $active);

            return [$parent->getRenderRevision() > $before[0], $widget->getRenderRevision() > $before[1]];
        };

        $this->assertSame([false, false], $changes('error', false));
        $this->assertSame([true, true], $changes('error', true));
        $this->assertSame([false, false], $changes('error', true));
        $this->assertSame([true, true], $changes('error', false));
    }

    public function testCustomStatesDoNotClashWithTheBuiltInOnes()
    {
        $styleSheet = new StyleSheet([
            ':focus' => new Style()->withBold(),
            ':state(focus)' => new Style()->withItalic(),
        ]);
        new ContainerWidget()->add($input = new InputWidget());

        $input->setState('focus');
        $this->assertTrue($input->hasState('focus'));
        $this->assertSame(['state(focus)'], $input->getStateFlags());
        $this->assertNull($styleSheet->resolve($input)->getBold());
        $this->assertTrue($styleSheet->resolve($input)->getItalic());

        $input->setState('focus', false)->setFocused(true);
        $this->assertFalse($input->hasState('focus'));
        $this->assertSame(['focus'], $input->getStateFlags());
        $this->assertTrue($styleSheet->resolve($input)->getBold());
        $this->assertNull($styleSheet->resolve($input)->getItalic());
    }

    #[DataProvider('provideRefusedStates')]
    public function testRefusedStates(string $state)
    {
        $widget = new TextWidget('a');

        foreach ([true, false] as $active) {
            try {
                $widget->setState($state, $active);
                $this->fail('The state should be refused.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('is not valid', $e->getMessage());
            }
        }

        $this->assertSame(['root'], $widget->getStateFlags());
    }

    public static function provideRefusedStates(): iterable
    {
        yield [''];
        yield [':error'];
        yield ['state(error)'];
        yield ['a:b'];
        yield ['a b'];
        yield ['.a'];
        yield ['1'];
        yield ["error\n"];
    }

    public function testStateSelectorsAreAppliedOnTheNextFrame()
    {
        $renderer = new Renderer(new StyleSheet([
            '.field:state(error)' => new Style()->withBold(),
            TextWidget::class.':state(warning)' => new Style()->withItalic(),
            ':state(busy)' => new Style()->withUnderline(),
        ]));
        $root = new ContainerWidget()
            ->add($widget = new TextWidget('abc')->addStyleClass('field'))
            ->add(new TextWidget('def'));
        $before = $renderer->renderFrame($root, 10, 5)->toArray();

        foreach (['error' => "\x1b[1m", 'warning' => "\x1b[3m", 'busy' => "\x1b[4m"] as $state => $code) {
            $widget->setState($state);
            $lines = $renderer->renderFrame($root, 10, 5)->toArray();
            $this->assertStringContainsString($code, $lines[0]);
            $this->assertSame($before[1], $lines[1]);

            $widget->setState($state, false);
            $this->assertSame($before, $renderer->renderFrame($root, 10, 5)->toArray());
        }
    }

    public function testStateSelectorsApplyToElementsAndBreakpoints()
    {
        $styleSheet = new StyleSheet(['.field::cursor:state(error)' => new Style()->withBold()])
            ->addBreakpoint(100, '.field:state(error)', new Style()->withItalic());
        $widget = new TextWidget('a')->addStyleClass('field');

        $this->assertNull($styleSheet->resolveElement($widget, 'cursor')->getBold());
        $this->assertNull($styleSheet->resolve($widget, 100)->getItalic());

        $widget->setState('error');
        $this->assertTrue($styleSheet->resolveElement($widget, 'cursor')->getBold());
        $this->assertTrue($styleSheet->resolve($widget, 100)->getItalic());
        $this->assertNull($styleSheet->resolve($widget, 99)->getItalic());
    }

    public function testDisabledSelectorsAreAppliedOnTheNextFrame()
    {
        $input = new InputWidget()->setValue('abc');
        $renderer = new Renderer(new StyleSheet([
            ':disabled' => new Style()->withColor('red'),
            '.field:disabled' => new Style()->withUnderline(),
        ]));
        $root = new ContainerWidget()->add($input->addStyleClass('field'));

        $this->assertStringNotContainsString("\x1b[31m", $this->renderText($renderer, $root));
        $input->setDisabled();
        $this->assertStringContainsString("\x1b[31m", $text = $this->renderText($renderer, $root));
        $this->assertStringContainsString("\x1b[4m", $text);
        $input->setDisabled(false);
        $this->assertStringNotContainsString("\x1b[31m", $this->renderText($renderer, $root));
    }

    public function testDisabledWidgetsAreDimByDefaultButNotTheirContent()
    {
        $tabs = new TabsWidget()->add($content = new InputWidget()->setValue('content')->setLabel('One'));
        $tui = new Tui(terminal: $terminal = new VirtualTerminal(40, 10));
        $tui->add($tabs->setDisabled());
        $tui->requestRender();
        $tui->processRender();

        $this->assertMatchesRegularExpression('/\x1b\[2m[^\n]*One/', $terminal->getOutput());
        $this->assertStringContainsString('content', $terminal->getOutput());
        $this->assertDoesNotMatchRegularExpression('/\x1b\[2m[^\n]*content/', $terminal->getOutput());

        $terminal->clearOutput();
        $content->setDisabled();
        $tui->processRender();
        $this->assertMatchesRegularExpression('/\x1b\[2m[^\n]*content/', $terminal->getOutput());
    }

    private function renderText(Renderer $renderer, ContainerWidget $root): string
    {
        return implode("\n", $renderer->renderFrame($root, 40, 10)->toArray());
    }
}
