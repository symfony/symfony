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
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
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
        $this->assertSame(['root', 'error', 'read-only'], $widget->getStateFlags());

        $widget->setState('error', false);
        $this->assertFalse($widget->hasState('error'));
        $this->assertSame(['root', 'read-only'], $widget->getStateFlags());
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

    public function testHasStateKnowsTheBuiltInStates()
    {
        $input = new InputWidget();
        $this->assertTrue($input->hasState('root'));
        $this->assertFalse($input->hasState('focus'));

        new ContainerWidget()->add($input);
        $input->setFocused(true);
        $this->assertFalse($input->hasState('root'));
        $this->assertTrue($input->hasState('focus'));
    }

    #[DataProvider('provideRefusedStates')]
    public function testRefusedStates(string $state, string $message)
    {
        $widget = new TextWidget('a');

        foreach ([true, false] as $active) {
            try {
                $widget->setState($state, $active);
                $this->fail('The state should be refused.');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }

        $this->assertSame(['root'], $widget->getStateFlags());
    }

    public static function provideRefusedStates(): iterable
    {
        yield ['root', 'is managed by the component'];
        yield ['focus', 'is managed by the component'];
        yield ['', 'is not valid'];
        yield [':error', 'is not valid'];
        yield ['a:b', 'is not valid'];
        yield ['a b', 'is not valid'];
        yield ['.a', 'is not valid'];
        yield ['1', 'is not valid'];
        yield ["error\n", 'is not valid'];
    }

    public function testStateSelectorsAreAppliedOnTheNextFrame()
    {
        $renderer = new Renderer(new StyleSheet([
            '.field:error' => new Style()->withBold(),
            TextWidget::class.':warning' => new Style()->withItalic(),
            ':busy' => new Style()->withUnderline(),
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
        $styleSheet = new StyleSheet(['.field::cursor:error' => new Style()->withBold()])
            ->addBreakpoint(100, '.field:error', new Style()->withItalic());
        $widget = new TextWidget('a')->addStyleClass('field');

        $this->assertNull($styleSheet->resolveElement($widget, 'cursor')->getBold());
        $this->assertNull($styleSheet->resolve($widget, 100)->getItalic());

        $widget->setState('error');
        $this->assertTrue($styleSheet->resolveElement($widget, 'cursor')->getBold());
        $this->assertTrue($styleSheet->resolve($widget, 100)->getItalic());
        $this->assertNull($styleSheet->resolve($widget, 99)->getItalic());
    }
}
