<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarDumper\Tests\Command\Descriptor;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Command\Descriptor\TuiDumpNode;
use Symfony\Component\VarDumper\Command\Descriptor\TuiDumpRenderer;
use Symfony\Component\VarDumper\Command\Descriptor\TuiDumpWidget;

class TuiDumpWidgetTest extends TestCase
{
    public function testAppendingPreservesSelectionAndExpandedNodes()
    {
        $renderer = new TuiDumpRenderer();
        $cloner = new VarCloner();
        $widget = new TuiDumpWidget();
        $context = new RenderContext(80, 12);
        $help = 'Up/Down navigate  Left/Right collapse/expand  ? help  q quit';
        $this->assertSame([$help, 'Waiting for dumps...'], \array_slice($widget->render($context), 0, 2));
        $this->assertSame('0/25 logs - change limit with l', $widget->render($context)[11]);
        $widget->append($renderer->render($cloner->cloneVar(['nested' => ['hidden' => 42]])));

        $this->assertSame($help, $widget->render($context)[0]);
        $this->assertStringNotContainsString('Waiting for dumps...', $this->render($widget, $context));
        $this->assertStringNotContainsString('nested', $this->render($widget, $context));

        $widget->navigate(Key::RIGHT, 80, 12);
        $this->assertStringContainsString('► "nested"', $this->render($widget, $context));
        $this->assertStringNotContainsString('hidden', $this->render($widget, $context));

        $widget->navigate(Key::DOWN, 80, 12);
        $widget->navigate(Key::RIGHT, 80, 12);
        $before = $this->render($widget, $context);
        $this->assertStringContainsString('*   ▼ "nested"', $before);
        $this->assertStringContainsString('"hidden" => 42', $before);

        $widget->append($renderer->render($cloner->cloneVar('new dump')));
        $after = $this->render($widget, $context);
        $this->assertStringStartsWith(rtrim(explode('1/25 logs', $before)[0])."\n", $after);
        $this->assertStringContainsString('new dump', $after);

        $widget->navigate(Key::LEFT, 80, 12);
        $after = $this->render($widget, $context);
        $this->assertStringContainsString('*   ► "nested"', $after);
        $this->assertStringNotContainsString('hidden', $after);
    }

    public function testPageNavigationUsesViewportHeightAndClampsAtBoundaries()
    {
        $widget = new TuiDumpWidget();
        foreach (range(0, 9) as $row) {
            $widget->append(new TuiDumpNode('row '.$row));
        }

        $context = new RenderContext(80, 6);
        $widget->navigate(Key::PAGE_DOWN, 80, 6);
        $this->assertStringContainsString('*   row 3', $this->render($widget, $context));
        $this->assertStringContainsString('row 6', $this->render($widget, $context));

        $context = new RenderContext(80, 9);
        $widget->navigate(Key::PAGE_DOWN, 80, 9);
        $widget->navigate(Key::PAGE_DOWN, 80, 9);
        $this->assertStringContainsString('*   row 9', $this->render($widget, $context));
        $widget->navigate(Key::PAGE_UP, 80, 9);
        $this->assertStringContainsString('*   row 3', $this->render($widget, $context));
        $widget->navigate(Key::PAGE_UP, 80, 9);
        $this->assertStringContainsString('*   row 0', $this->render($widget, $context));
    }

    public function testToggleNavigationCopyAndHelpPreserveSelection()
    {
        $widget = new TuiDumpWidget();
        $renderer = new TuiDumpRenderer();
        $cloner = new VarCloner();
        $value = "two lines\nwithout dump formatting";
        $widget->append($renderer->render($cloner->cloneVar([
            'scalar' => $value,
            'first' => [42],
            'second' => [false],
        ])));
        $context = new RenderContext(80, 12);

        $widget->navigate(Key::RIGHT, 80, 12);
        $widget->navigate(Key::DOWN, 80, 12);
        $this->assertSame($value, $widget->getSelectedCopyText());
        $before = $this->render($widget, $context);
        $widget->showCopyPreview($value);
        $this->assertStringContainsString($value, $this->render($widget, $context));
        $this->assertStringNotContainsString('"scalar"', $this->render($widget, $context));
        $this->assertTrue($widget->closeCopyPreview());
        $this->assertSame($before, $this->render($widget, $context));

        $widget->navigate(Key::shift(Key::DOWN), 80, 12);
        $this->assertStringContainsString('*   ► "first"', $this->render($widget, $context));
        $this->assertNull($widget->getSelectedCopyText());

        $widget->navigate(Key::shift(Key::DOWN), 80, 12);
        $this->assertStringContainsString('*   ► "second"', $this->render($widget, $context));
        $widget->navigate(Key::shift(Key::UP), 80, 12);

        $before = $this->render($widget, $context);
        $widget->toggleHelp();
        $this->assertStringContainsString('Shift+Up/Down', $this->render($widget, $context));
        $this->assertStringContainsString('Return           Toggle the selected branch', $this->render($widget, $context));
        $this->assertStringContainsString('PgUp/PgDn', $this->render($widget, $context));
        $this->assertStringNotContainsString('"first"', $this->render($widget, $context));
        $widget->navigate(Key::DOWN, 80, 12);
        $widget->toggleHelp();
        $this->assertSame($before, $this->render($widget, $context));

        $widget->navigate(Key::ENTER, 80, 12);
        $this->assertStringContainsString('*   ▼ "first"', $this->render($widget, $context));
        $widget->navigate(Key::ENTER, 80, 12);
        $this->assertSame($before, $this->render($widget, $context));
    }

    public function testChangingLimitTrimsDumpsAndAllowsNewOnesWhenRaised()
    {
        $widget = new TuiDumpWidget();
        $context = new RenderContext(80, 8);
        foreach (['first', 'second', 'third'] as $label) {
            $widget->append(new TuiDumpNode($label));
        }
        $widget->navigate(Key::PAGE_DOWN, 80, 8);

        $widget->openLimitInput();
        $this->assertStringContainsString('New limit', $widget->render($context)[7]);
        $widget->handleLimitInput("\x15");
        $widget->handleLimitInput('0');
        $widget->handleLimitInput("\r");
        $this->assertStringContainsString('Enter a positive integer', $widget->render($context)[7]);

        $widget->handleLimitInput("\x15");
        $widget->handleLimitInput('2');
        $widget->handleLimitInput("\r");
        $this->assertTrue($widget->isFull());
        $this->assertStringContainsString('*   second', $this->render($widget, $context));
        $this->assertStringNotContainsString('third', $this->render($widget, $context));
        $this->assertSame('2/2 logs - change limit with l', $widget->render($context)[7]);
        $widget->showIgnoredDump('ignored first');
        $widget->showIgnoredDump('ignored latest');
        $this->assertStringNotContainsString('ignored first', $this->render($widget, $context));
        $this->assertStringContainsString("second\n  Limit exceeded, Ignored ignored latest", $this->render($widget, $context));
        $this->assertStringContainsString("\033[1;33mLimit exceeded", $widget->render($context)[3]);

        $widget->openLimitInput();
        $widget->handleLimitInput("\x1b");
        $this->assertTrue($widget->isFull());

        $widget->openLimitInput();
        $widget->handleLimitInput("\x15");
        $widget->handleLimitInput('3');
        $widget->handleLimitInput("\r");
        $this->assertFalse($widget->isFull());
        $this->assertStringNotContainsString('Limit exceeded', $this->render($widget, $context));
        $widget->append(new TuiDumpNode('new dump'));
        $this->assertSame('3/3 logs - change limit with l', $widget->render($context)[7]);
    }

    private function render(TuiDumpWidget $widget, RenderContext $context): string
    {
        return AnsiUtils::stripAnsiCodes(implode("\n", $widget->render($context)));
    }
}
