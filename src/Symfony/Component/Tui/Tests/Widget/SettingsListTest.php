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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\CancelEvent;
use Symfony\Component\Tui\Event\SelectEvent;
use Symfony\Component\Tui\Event\SettingChangeEvent;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Border;
use Symfony\Component\Tui\Style\Padding;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\SelectListWidget;
use Symfony\Component\Tui\Widget\SettingItem;
use Symfony\Component\Tui\Widget\SettingsListWidget;

class SettingsListTest extends TestCase
{
    public function testRenderShowsItems()
    {
        $widget = new SettingsListWidget($this->createItems());
        $lines = $widget->render(new RenderContext(80, 24));

        $this->assertStringContainsString('Theme', $lines[0]);
    }

    /**
     * @param string[] $expected
     */
    #[DataProvider('descriptionProvider')]
    public function testDescriptionIsWrapped(string $description, int $columns, array $expected)
    {
        $widget = new SettingsListWidget([new SettingItem('a', 'A', 'x', $description), new SettingItem('b', 'B', 'y')]);
        $lines = $widget->render(new RenderContext($columns, 24));

        // Without the setting above, and the other setting and the hint below
        $this->assertSame($expected, array_map(AnsiUtils::stripAnsiCodes(...), \array_slice($lines, 1, -2)));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual($columns, AnsiUtils::visibleWidth($line));
        }
    }

    /**
     * @return iterable<string, array{string, int, string[]}>
     */
    public static function descriptionProvider(): iterable
    {
        yield 'fits' => ['Color theme', 20, ['  Color theme']];
        yield 'longer than a row' => ['The color theme of the terminal', 20, ['  The color theme of', '  the terminal']];
        yield 'line breaks' => ["one\ntwo\r\nthree", 20, ['  one', '  two', '  three']];
        yield 'narrower than the indent' => [str_repeat('ab ', 20), 2, []];
    }

    public function testEachRowOfTheDescriptionIsStyled()
    {
        [$widget, $tui] = $this->createWithTui(new SettingsListWidget([new SettingItem('a', 'A', 'x', "one\ntwo")]));

        $this->assertSame(["  \x1b[90mone\x1b[39m", "  \x1b[90mtwo\x1b[39m"], \array_slice($widget->render(new RenderContext(20, 24)), 1, 2));
    }

    /**
     * @param array<string, string[]> $keybindings
     */
    #[DataProvider('hintProvider')]
    public function testHintNamesTheConfiguredKeys(array $keybindings, string $expectedHint)
    {
        $widget = new SettingsListWidget($this->createItems());
        $widget->setKeybindings(new Keybindings($keybindings));
        $lines = $widget->render(new RenderContext(80, 24));

        $this->assertSame($expectedHint, AnsiUtils::stripAnsiCodes(end($lines)));
    }

    /**
     * @return iterable<string, array{array<string, string[]>, string}>
     */
    public static function hintProvider(): iterable
    {
        yield 'default keys' => [[], '  ↑↓ Navigate  Enter/Space Activate  Esc Cancel'];
        yield 'other keys' => [
            ['select_up' => ['k', 'up'], 'select_down' => ['j', 'down'], 'select_confirm' => ['ctrl+y'], 'select_cancel' => ['f10']],
            '  K/J Navigate  Ctrl+Y/Space Activate  F10 Cancel',
        ];
        yield 'space to confirm' => [['select_confirm' => ['space']], '  ↑↓ Navigate  Space Activate  Esc Cancel'];
        yield 'actions without a key' => [['select_confirm' => [], 'select_cancel' => []], '  ↑↓ Navigate  Space Activate'];
    }

    public function testChangingTheKeysRendersTheHintAgain()
    {
        $widget = new SettingsListWidget($this->createItems());
        $renderer = new Renderer();
        $renderer->renderWidgetLines($widget, new RenderContext(80, 24));

        $widget->setKeybindings(new Keybindings(['select_cancel' => ['f10']]));
        $lines = $renderer->renderWidgetLines($widget, new RenderContext(80, 24))->toArray();

        $this->assertSame('  ↑↓ Navigate  Enter/Space Activate  F10 Cancel', AnsiUtils::stripAnsiCodes(end($lines)));
    }

    public function testCycleValueRight()
    {
        [$widget, $tui] = $this->createWithTui();

        $this->assertSame('dark', $widget->getValue('theme'));

        // Right arrow cycles forward
        $widget->handleInput("\x1b[C");

        $this->assertSame('auto', $widget->getValue('theme'));
    }

    public function testCycleValueLeft()
    {
        [$widget, $tui] = $this->createWithTui();

        $this->assertSame('dark', $widget->getValue('theme'));

        // Left arrow cycles backward
        $widget->handleInput("\x1b[D");

        $this->assertSame('light', $widget->getValue('theme'));
    }

    public function testOnChangeCallback()
    {
        [$widget, $tui] = $this->createWithTui();

        $changedId = null;
        $changedValue = null;
        $tui->addListener(static function (SettingChangeEvent $e) use (&$changedId, &$changedValue) {
            $changedId = $e->getId();
            $changedValue = $e->getValue();
        });

        // Cycle theme value
        $widget->handleInput("\x1b[C");

        $this->assertSame('theme', $changedId);
        $this->assertSame('auto', $changedValue);
    }

    public function testOnCancelCallback()
    {
        [$widget, $tui] = $this->createWithTui();

        $cancelled = false;
        $tui->addListener(static function (CancelEvent $e) use (&$cancelled) {
            $cancelled = true;
        });

        // Escape
        $widget->handleInput("\x1b");

        $this->assertTrue($cancelled);
    }

    public function testNavigateDown()
    {
        [$widget, $tui] = $this->createWithTui();

        // Navigate down
        $widget->handleInput("\x1b[B");

        // Cycle the now-selected item (Font Size)
        $widget->handleInput("\x1b[C");

        $this->assertSame('large', $widget->getValue('fontSize'));
    }

    public function testHomeAndEndGoToTheFirstAndLastItems()
    {
        $widget = new SettingsListWidget([
            new SettingItem('a', 'A', '1'),
            new SettingItem('b', 'B', '2'),
            new SettingItem('c', 'C', '3'),
            new SettingItem('d', 'D', '4'),
        ], 2);
        $renderer = new Renderer();
        $render = static fn () => AnsiUtils::stripAnsiCodes(implode("\n", $renderer->renderWidgetLines($widget, new RenderContext(80, 24))->toArray()));
        $this->assertStringContainsString('→ A', $render());

        $widget->handleInput("\x1b[F");
        $this->assertStringContainsString('→ D', $render());

        $widget->handleInput("\x1b[H");
        $this->assertStringContainsString('→ A', $render());
    }

    public function testSubmenuRenderedThroughRenderer()
    {
        // Create a settings widget with a submenu that has a border
        $submenuWidget = null;
        $items = [
            new SettingItem(
                id: 'model',
                label: 'Model',
                currentValue: 'gpt-4',
                submenu: static function (string $currentValue, callable $onDone) use (&$submenuWidget) {
                    $list = new SelectListWidget([
                        ['value' => 'gpt-4', 'label' => 'GPT-4'],
                        ['value' => 'claude', 'label' => 'Claude'],
                    ], 5);

                    // Events are wired by SettingsListWidget via the dispatcher

                    // Add a border to the submenu to verify it's applied through the Renderer
                    $list->setStyle(new Style(padding: new Padding(1, 2, 1, 2)));

                    $submenuWidget = $list;

                    return $list;
                },
            ),
        ];

        $widget = new SettingsListWidget($items);
        [$widget, $tui] = $this->createWithTui($widget);

        // Activate the submenu
        $widget->handleInput("\r");

        // Verify the submenu is now a child
        $this->assertCount(1, $widget->all());
        $this->assertSame($submenuWidget, $widget->all()[0]);

        // Render through the Renderer (which applies chrome)
        $renderer = new Renderer();
        $lines = $renderer->renderWidgetLines($widget, new RenderContext(60, 20))->toArray();

        // The submenu's padding should have been applied by the Renderer.
        // Without the fix, render() would call submenu->render() directly,
        // skipping the Renderer pipeline and its chrome application.
        // With padding (top: 1, left: 2), the first line should be blank padding
        // and content lines should have left padding
        $firstNonEmpty = null;
        foreach ($lines as $i => $line) {
            if ('' !== trim(AnsiUtils::stripAnsiCodes($line))) {
                $firstNonEmpty = $i;
                break;
            }
        }

        // With top padding of 1, the first non-empty line should be at index 1 or later
        $this->assertGreaterThanOrEqual(1, $firstNonEmpty, 'Submenu padding should be applied by the Renderer');
    }

    public function testSubmenuCloseSetsChildrenEmpty()
    {
        $onDoneCallback = null;
        $items = [
            new SettingItem(
                id: 'model',
                label: 'Model',
                currentValue: 'gpt-4',
                submenu: static function (string $currentValue, callable $onDone) use (&$onDoneCallback) {
                    $onDoneCallback = $onDone;

                    $list = new SelectListWidget([
                        ['value' => 'gpt-4', 'label' => 'GPT-4'],
                    ], 5);

                    // Events are wired by SettingsListWidget via the dispatcher

                    return $list;
                },
            ),
        ];

        $widget = new SettingsListWidget($items);
        [$widget, $tui] = $this->createWithTui($widget);

        // Open submenu
        $widget->handleInput("\r");
        $this->assertCount(1, $widget->all());

        // Close submenu via callback
        ($onDoneCallback)(null);
        $this->assertSame([], $widget->all());
    }

    public function testDisabledSubmenuGetsNoInput()
    {
        $submenu = new SelectListWidget([
            ['value' => 'gpt-4', 'label' => 'GPT-4'],
            ['value' => 'claude', 'label' => 'Claude'],
        ], 5);
        [$widget] = $this->createWithTui(new SettingsListWidget([
            new SettingItem('model', 'Model', 'gpt-4', null, [], static fn () => $submenu),
        ]));
        $widget->handleInput("\r");

        $submenu->setDisabled();
        $widget->handleInput("\x1b[B");
        $this->assertSame('gpt-4', $submenu->getSelectedItem()['value']);

        $submenu->setDisabled(false);
        $widget->handleInput("\x1b[B");
        $this->assertSame('claude', $submenu->getSelectedItem()['value']);
    }

    public function testDetachClearsActiveSubmenu()
    {
        $items = [
            new SettingItem(
                id: 'model',
                label: 'Model',
                currentValue: 'gpt-4',
                submenu: static function (string $currentValue, callable $onDone) {
                    $list = new SelectListWidget([
                        ['value' => 'gpt-4', 'label' => 'GPT-4'],
                        ['value' => 'claude', 'label' => 'Claude'],
                    ], 5);

                    // Events are wired by SettingsListWidget via the dispatcher

                    return $list;
                },
            ),
        ];

        $widget = new SettingsListWidget($items);
        [$widget, $tui] = $this->createWithTui($widget);

        // Open submenu
        $widget->handleInput("\r");
        $this->assertCount(1, $widget->all());

        // Detach the settings widget (simulating overlay close)
        $tui->remove($widget);

        // The active submenu reference should be cleared
        $this->assertSame([], $widget->all());
    }

    public function testSubmenuListenersCleanedUpOnDetach()
    {
        $items = [
            new SettingItem(
                id: 'model',
                label: 'Model',
                currentValue: 'gpt-4',
                submenu: static fn (string $currentValue, callable $onDone) => new SelectListWidget([
                    ['value' => 'gpt-4', 'label' => 'GPT-4'],
                    ['value' => 'claude', 'label' => 'Claude'],
                ], 5),
            ),
        ];

        $widget = new SettingsListWidget($items);
        [$widget, $tui] = $this->createWithTui($widget);

        $dispatcher = $tui->getEventDispatcher();

        $selectBefore = $dispatcher->getListeners(SelectEvent::class);
        $cancelBefore = $dispatcher->getListeners(CancelEvent::class);

        // Open submenu; adds listeners to global dispatcher
        $widget->handleInput("\r");
        $this->assertCount(\count($selectBefore) + 1, $dispatcher->getListeners(SelectEvent::class));
        $this->assertCount(\count($cancelBefore) + 1, $dispatcher->getListeners(CancelEvent::class));

        // Detach the settings widget while submenu is open
        $tui->remove($widget);

        // Submenu listeners should be cleaned up
        $this->assertCount(\count($selectBefore), $dispatcher->getListeners(SelectEvent::class));
        $this->assertCount(\count($cancelBefore), $dispatcher->getListeners(CancelEvent::class));
    }

    public function testALabelOrValueWithLineBreaksStaysOnItsRow()
    {
        $widget = new SettingsListWidget([
            new SettingItem('a', "one\r\ntwo", "three\nfour"),
            new SettingItem('b', "five\nsix", 'seven'),
        ]);
        $lines = array_map(AnsiUtils::stripAnsiCodes(...), $widget->render(new RenderContext(30, 24)));

        $this->assertCount(3, $lines);
        $this->assertSame('→ one two         three four', $lines[0]);
        $this->assertSame('  five six             seven', $lines[1]);
    }

    public function testUpdateValue()
    {
        $widget = new SettingsListWidget($this->createItems());

        $widget->updateValue('theme', 'auto');

        $this->assertSame('auto', $widget->getValue('theme'));
    }

    public function testGetValueReturnsNullForUnknownId()
    {
        $widget = new SettingsListWidget($this->createItems());

        $this->assertNull($widget->getValue('nonexistent'));
    }

    /**
     * @return list<SettingItem>
     */
    private function createItems(): array
    {
        return [
            new SettingItem(
                id: 'theme',
                label: 'Theme',
                currentValue: 'dark',
                description: 'Color theme',
                values: ['light', 'dark', 'auto'],
            ),
            new SettingItem(
                id: 'fontSize',
                label: 'Font Size',
                currentValue: 'medium',
                values: ['small', 'medium', 'large'],
            ),
        ];
    }

    /**
     * @return array{SettingsListWidget, Tui}
     */
    private function createWithTui(?SettingsListWidget $widget = null): array
    {
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(terminal: $terminal);
        $widget ??= new SettingsListWidget($this->createItems());
        $tui->add($widget);

        return [$widget, $tui];
    }

    /**
     * A setting can hold a value that is not one of the ones it offers --
     * SettingItem takes the current value independently of the list, and
     * updateValue() accepts anything.
     */
    public function testCyclingFromAValueThatIsNotInTheList()
    {
        $this->assertSame('light', $this->cycleFromCustomValue("\x1b[C"), 'Right steps onto the first value.');
        $this->assertSame('dark', $this->cycleFromCustomValue("\x1b[D"), 'Left steps onto the last value.');
        $this->assertSame('light', $this->cycleFromCustomValue("\r"), 'Enter agrees with Right.');
    }

    public function testCyclingFromTheFirstValueIsUnchanged()
    {
        $item = new SettingItem('theme', 'Theme', 'light', null, ['light', 'dark']);
        $widget = new SettingsListWidget([$item]);

        $widget->handleInput("\x1b[C");
        $this->assertSame('dark', $widget->getValue('theme'));

        $widget->handleInput("\x1b[D");
        $this->assertSame('light', $widget->getValue('theme'));
    }

    private function cycleFromCustomValue(string $key): string
    {
        $item = new SettingItem('theme', 'Theme', 'custom', null, ['light', 'dark']);
        $widget = new SettingsListWidget([$item]);
        $widget->handleInput($key);

        return $widget->getValue('theme');
    }
}
