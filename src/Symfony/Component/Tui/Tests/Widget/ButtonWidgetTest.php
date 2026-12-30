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
use Symfony\Component\Tui\Event\PressEvent;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ButtonWidget;
use Symfony\Component\Tui\Widget\InputWidget;

class ButtonWidgetTest extends TestCase
{
    #[DataProvider('provideKeys')]
    public function testPress(string $key, int $expected)
    {
        [$tui, $button] = $this->createTui();
        $targets = [];
        $button->onPress(static function (PressEvent $event) use (&$targets): void {
            $targets[] = $event->getTarget();
        });

        $tui->handleInput($key);

        $this->assertSame(array_fill(0, $expected, $button), $targets);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function provideKeys(): iterable
    {
        yield 'Enter' => ["\r", 1];
        yield 'Space' => [' ', 1];
        yield 'Enter with the Kitty protocol' => ["\x1b[13u", 1];
        yield 'Space with the Kitty protocol' => ["\x1b[32u", 1];
        yield 'letter' => ['a', 0];
        yield 'Escape' => ["\x1b", 0];
    }

    public function testCustomKeybindings()
    {
        [$tui, $button] = $this->createTui();
        $pressed = 0;
        $button->setKeybindings(new Keybindings(['press' => ['ctrl+s']]))->onPress(static function () use (&$pressed): void {
            ++$pressed;
        });

        $tui->handleInput("\r");
        $this->assertSame(0, $pressed);

        $tui->handleInput("\x13");
        $this->assertSame(1, $pressed);
    }

    public function testOnInputCanHandleTheKeyFirst()
    {
        [$tui, $button] = $this->createTui();
        $pressed = 0;
        $button->onInput(static fn (string $data): bool => ' ' === $data)->onPress(static function () use (&$pressed): void {
            ++$pressed;
        });

        $tui->handleInput(' ');
        $this->assertSame(0, $pressed);

        $tui->handleInput("\r");
        $this->assertSame(1, $pressed);
    }

    public function testDisabledButtonIsNeitherFocusedNorPressed()
    {
        [$tui, $button] = $this->createTui();
        $tui->add($input = new InputWidget());
        $pressed = 0;
        $button->setDisabled()->onPress(static function () use (&$pressed): void {
            ++$pressed;
        });

        $tui->handleInput("\r");
        $tui->handleInput("\x1b[17~");

        $this->assertSame(0, $pressed);
        $this->assertTrue($input->isFocused());
    }

    #[DataProvider('provideTexts')]
    public function testRender(string $text, int $columns, string $expected)
    {
        $lines = array_map(AnsiUtils::stripAnsiCodes(...), new ButtonWidget($text)->render(new RenderContext($columns, 5)));

        $this->assertSame([$expected], $lines);
        $this->assertLessThanOrEqual($columns, AnsiUtils::visibleWidth($lines[0]));
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function provideTexts(): iterable
    {
        yield 'text' => ['Save', 20, '[ Save ]'];
        yield 'exact width' => ['Save', 8, '[ Save ]'];
        yield 'too long' => ['Save', 7, '[ Sa… ]'];
        yield 'narrower than the brackets' => ['Save', 3, '[ …'];
        yield 'wide characters' => ['保存', 7, '[ 保… ]'];
        yield 'several lines' => ["Save\nall", 20, '[ Save all ]'];
        yield 'control characters' => ["Sa\x1bve\x07\xff", 20, '[ Save ]'];
        yield 'no text' => ['', 20, '[  ]'];
    }

    public function testDefaultStyles()
    {
        [$tui, $button, $terminal] = $this->createTui();
        $tui->processRender();
        $this->assertStringContainsString("\x1b[7m[ Save ]\x1b[27m", $terminal->getOutput());

        $terminal->clearOutput();
        $button->setDisabled();
        $tui->processRender();
        $this->assertStringContainsString("\x1b[2m[ Save ]\x1b[22m", $terminal->getOutput());
    }

    public function testSetText()
    {
        [$tui, $button, $terminal] = $this->createTui();
        $tui->processRender();
        $terminal->clearOutput();

        $this->assertSame('Saved', $button->setText("Sa\x1bved")->getText());
        $tui->requestRender();
        $tui->processRender();

        $this->assertStringContainsString('[ Saved ]', $terminal->getOutput());
    }

    /**
     * @return array{Tui, ButtonWidget, VirtualTerminal}
     */
    private function createTui(): array
    {
        $tui = new Tui(terminal: $terminal = new VirtualTerminal(20, 5));
        $tui->add($button = new ButtonWidget('Save'));
        $tui->setFocus($button);
        $tui->start();

        return [$tui, $button, $terminal];
    }
}
