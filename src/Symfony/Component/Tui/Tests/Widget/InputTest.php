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
use Symfony\Component\Tui\Event\ChangeEvent;
use Symfony\Component\Tui\Event\SubmitEvent;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\CursorShape;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\BracketedPasteTrait;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\FocusableTrait;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\Tui\Widget\KeybindingsTrait;
use Symfony\Component\Tui\Widget\Util\StringUtils;

class InputTest extends TestCase
{
    public function testRenderEmpty()
    {
        $input = new InputWidget();
        $lines = $input->render(new RenderContext(40, 24));

        $this->assertCount(1, $lines);
        $this->assertStringContainsString('>', $lines[0]);
    }

    public function testRenderWithEmptyPrompt()
    {
        $input = new InputWidget();
        $input->setPrompt('');
        $input->setValue('Hello');
        $lines = $input->render(new RenderContext(40, 24));

        $this->assertCount(1, $lines);
        // Full width available for text, no prompt prefix
        $this->assertSame(40, AnsiUtils::visibleWidth($lines[0]));
        $stripped = AnsiUtils::stripAnsiCodes($lines[0]);
        $this->assertStringNotContainsString('> ', substr($stripped, 0, 2));
    }

    /**
     * Regression: prompt width was calculated with strlen(), which returns
     * byte count instead of visible column width, breaking layout for
     * multi-byte prompts.
     *
     * @see https://github.com/fabpot/into-the-void/issues/280
     */
    #[DataProvider('promptRenderingProvider')]
    public function testRenderWithPrompt(string $prompt, string $value)
    {
        $input = new InputWidget();
        $input->setPrompt($prompt);
        $input->setValue($value);
        $lines = $input->render(new RenderContext(40, 24));

        $this->assertCount(1, $lines);
        $this->assertSame(40, AnsiUtils::visibleWidth($lines[0]));
        $this->assertStringContainsString($value, AnsiUtils::stripAnsiCodes($lines[0]));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function promptRenderingProvider(): iterable
    {
        yield 'plain text' => ['Email: ', 'test@example.com'];
        yield 'emoji (multi-byte width)' => ['🔍 ', 'search term'];
        yield 'ANSI styled' => ["\033[1m> \033[0m", 'styled'];
        yield 'CJK characters' => ['検索: ', 'query'];
    }

    public function testRenderWithValue()
    {
        $input = new InputWidget();
        $input->setValue('Hello');
        $lines = $input->render(new RenderContext(40, 24));

        // The value is rendered with the first char in inverse video (cursor)
        // So we check for "ello" (rest of word) and the line contains the value
        $this->assertStringContainsString('ello', $lines[0]);
    }

    public function testTypeKittyKeypadKeys()
    {
        $input = new InputWidget();

        // Keypad 4, 2, a key release, then keypad Home before typing x
        foreach (["\x1b[57403u", "\x1b[57401u", "\x1b[57401;1:3u", "\x1b[57423u", 'x'] as $data) {
            $input->handleInput($data);
        }

        $this->assertSame('x42', $input->getValue());
    }

    /**
     * @param list<string> $keys
     */
    #[DataProvider('typedTextProvider')]
    public function testCustomWidgetReadsTheSameTextWithThePublicMethods(array $keys, string $expected)
    {
        $custom = new class extends AbstractWidget implements FocusableInterface {
            use BracketedPasteTrait;
            use FocusableTrait;
            use KeybindingsTrait;

            public string $text = '';

            public function handleInput(string $data): void
            {
                if (null !== $paste = $this->processBracketedPaste($data)) {
                    $this->text .= StringUtils::stripControlBytes(StringUtils::sanitizeUtf8($paste));
                }

                $data = $this->getKeybindings()->getParser()->decodePrintable($data) ?? $data;
                if (!StringUtils::hasControlChars($data)) {
                    $this->text .= StringUtils::sanitizeUtf8($data);
                }
            }

            public function render(RenderContext $context): array
            {
                return [$this->text];
            }
        };
        $input = new InputWidget();

        foreach ($keys as $key) {
            $custom->handleInput($key);
            $input->handleInput($key);
        }

        $this->assertSame($expected, $input->getValue());
        $this->assertSame($expected, $custom->text);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function typedTextProvider(): iterable
    {
        yield 'plain letters' => [['a', 'B', ' ', '1'], 'aB 1'];
        yield 'shifted letter in the Kitty format' => [["\x1b[97:65;2u"], 'A'];
        yield 'keypad digit' => [["\x1b[57400u"], '1'];
        yield 'shifted letter in the xterm format' => [["\x1b[27;2;65~"], 'A'];
        yield 'key release' => [["\x1b[97;1:1u", "\x1b[97;1:3u"], 'a'];
        yield 'control key' => [['a', "\x07", "\x1b[103;5u", "\x1b[27;5;103~", 'b'], 'ab'];
        yield 'function key' => [['a', "\x1b[15~", 'b'], 'ab'];
        yield 'multibyte text' => [['é', '日本', '👩‍💻', "\x1b[233:201;2u"], 'é日本👩‍💻É'];
        yield 'invalid UTF-8' => [["a\xffb"], 'ab'];
        yield 'paste' => [["\x1b[200~a\x1bb\xffc\x1b[201~d"], 'abcd'];
    }

    public function testTypeKeysInTheXtermFormat()
    {
        $input = new InputWidget();

        // Shift+E, ", Shift+A, Shift+Backspace, then Ctrl+A before typing Shift+X
        foreach (["\x1b[27;2;69~", "\x1b[27;2;34~", "\x1b[27;2;65~", "\x1b[27;2;127~", "\x1b[27;5;97~", "\x1b[27;2;88~"] as $data) {
            $input->handleInput($data);
        }

        $this->assertSame('XE"', $input->getValue());
    }

    public function testTypeCharacter()
    {
        $input = new InputWidget();
        $input->handleInput('H');
        $input->handleInput('i');

        $this->assertSame('Hi', $input->getValue());
    }

    public function testBackspace()
    {
        $input = new InputWidget();
        $input->setValue('Hello');
        // Move cursor to end first (Ctrl+E)
        $input->handleInput("\x05");
        $input->handleInput("\x7f"); // Backspace

        $this->assertSame('Hell', $input->getValue());
    }

    public function testOnSubmitCallback()
    {
        [$input, $tui] = $this->createInputWithTui();

        $submitted = null;
        $tui->addListener(static function (SubmitEvent $e) use (&$submitted) {
            $submitted = $e->getValue();
        });

        $input->setValue('test');
        $input->handleInput("\r"); // Enter

        $this->assertSame('test', $submitted);
    }

    public function testOnCancelCallback()
    {
        [$input, $tui] = $this->createInputWithTui();

        $cancelled = false;
        $tui->addListener(static function (CancelEvent $e) use (&$cancelled) {
            $cancelled = true;
        });

        $input->handleInput("\x1b"); // Escape

        $this->assertTrue($cancelled);
    }

    public function testOnInputCallbackConsumesEvent()
    {
        $input = new InputWidget();

        $intercepted = false;
        $input->onInput(static function (string $data) use (&$intercepted): bool {
            if ('x' === $data) {
                $intercepted = true;

                return true;
            }

            return false;
        });

        $input->handleInput('x');
        $this->assertTrue($intercepted);
        $this->assertSame('', $input->getValue(), 'Consumed input should not be typed');
    }

    public function testOnInputCallbackPassesThrough()
    {
        $input = new InputWidget();

        $input->onInput(static fn (string $data): bool => 'x' === $data);

        $input->handleInput('y');
        $this->assertSame('y', $input->getValue(), 'Non-consumed input should be typed');
    }

    public function testCursorMovement()
    {
        $input = new InputWidget();
        $input->setValue('Hello');

        // Move to start
        $input->handleInput("\x01"); // Ctrl+A

        // Type at start
        $input->handleInput('X');

        $this->assertSame('XHello', $input->getValue());
    }

    public function testDeleteWordBackwardWithAltBackspace()
    {
        $input = new InputWidget();
        $input->setValue('hello world');
        // Move cursor to end
        $input->handleInput("\x05"); // Ctrl+E
        // Alt+Backspace (legacy: ESC + DEL)
        $input->handleInput("\x1b\x7f");

        $this->assertSame('hello ', $input->getValue());
    }

    public function testDeleteWordBackwardWithCtrlW()
    {
        $input = new InputWidget();
        $input->setValue('hello world');
        // Move cursor to end
        $input->handleInput("\x05"); // Ctrl+E
        // Ctrl+W
        $input->handleInput("\x17");

        $this->assertSame('hello ', $input->getValue());
    }

    public function testDeleteToEnd()
    {
        $input = new InputWidget();
        $input->setValue('Hello World');

        // Move to position 5 (after "Hello")
        $input->handleInput("\x01"); // Start
        for ($i = 0; $i < 5; ++$i) {
            $input->handleInput("\x1b[C"); // Right arrow
        }

        // Delete to end
        $input->handleInput("\x0b"); // Ctrl+K

        $this->assertSame('Hello', $input->getValue());
    }

    public function testRenderLineWidth()
    {
        $input = new InputWidget();
        $input->setValue('Some text');
        $width = 40;
        $lines = $input->render(new RenderContext($width, 24));

        $this->assertSame($width, AnsiUtils::visibleWidth($lines[0]));
    }

    public function testFocusable()
    {
        $input = new InputWidget();

        $this->assertFalse($input->isFocused());

        $input->setFocused(true);
        $this->assertTrue($input->isFocused());

        $input->setFocused(false);
        $this->assertFalse($input->isFocused());
    }

    public function testOnChangeCallback()
    {
        [$input, $tui] = $this->createInputWithTui();

        $changedValue = null;
        $tui->addListener(static function (ChangeEvent $e) use (&$changedValue) {
            $changedValue = $e->getValue();
        });

        $input->handleInput('X');

        $this->assertSame('X', $changedValue);
    }

    /**
     * UTF-8 REGRESSION TESTS - Prevent invalid multi-byte character handling.
     * These tests ensure that cursor positioning and text manipulation
     * always work with complete graphemes, not byte boundaries.
     *
     * @see https://github.com/fabpot/into-the-void/issues/XXX
     */
    public function testUtf8BackspaceAfterSetValue()
    {
        // Regression: setValue() was using min() for cursor, keeping it at 0
        $input = new InputWidget();
        $input->setValue('café');
        $input->handleInput("\x7f"); // Backspace

        $this->assertSame('caf', $input->getValue());
        // Verify no invalid UTF-8
        $this->assertValidUtf8($input->getValue(), 'Value should be valid UTF-8');
    }

    public function testUtf8CursorMovementLeft()
    {
        // Regression: moveCursorLeft used byte decrement, could land mid-character
        $input = new InputWidget();
        $input->setValue('café');
        $input->handleInput("\x1b[D"); // Left arrow
        $input->handleInput("\x7f");   // Backspace (delete char before cursor)

        $this->assertSame('caé', $input->getValue());
    }

    public function testUtf8MultipleBackspaces()
    {
        $input = new InputWidget();
        $input->setValue('café');

        // Delete all characters one by one
        $input->handleInput("\x7f");
        $this->assertSame('caf', $input->getValue());

        $input->handleInput("\x7f");
        $this->assertSame('ca', $input->getValue());

        $input->handleInput("\x7f");
        $this->assertSame('c', $input->getValue());

        $input->handleInput("\x7f");
        $this->assertSame('', $input->getValue());
    }

    public function testUtf8TypeMultibyte()
    {
        $input = new InputWidget();
        $input->handleInput('h');
        $input->handleInput('i');
        $input->handleInput('é');
        $input->handleInput('s');

        $this->assertSame('hiés', $input->getValue());
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function utf8DeleteRangeProvider(): iterable
    {
        yield 'delete to start from middle' => [["\x01", "\x1b[C", "\x1b[C", "\x15"], 'fé'];
        yield 'delete to end from start' => [["\x01", "\x0b"], ''];
    }

    /**
     * @param list<string> $inputs
     */
    #[DataProvider('utf8DeleteRangeProvider')]
    public function testUtf8DeleteRange(array $inputs, string $expected)
    {
        $input = new InputWidget();
        $input->setValue('café');

        foreach ($inputs as $key) {
            $input->handleInput($key);
        }

        $this->assertSame($expected, $input->getValue());
    }

    public function testUtf8WordMovement()
    {
        $input = new InputWidget();
        $input->setValue('hello café');
        // Move to end
        $input->handleInput("\x05"); // Ctrl+E (end)

        // Delete to start should delete everything
        $input->handleInput("\x15"); // Ctrl+U (delete to start)
        $this->assertSame('', $input->getValue());
    }

    public function testUtf8ControlCharactersIgnored()
    {
        // Verify that only printable characters are inserted
        $input = new InputWidget();
        $input->handleInput('h');
        $input->handleInput('e');
        $input->handleInput("\x00"); // NULL byte - should be ignored
        $input->handleInput('l');

        $this->assertSame('hel', $input->getValue());
    }

    public function testInvalidUtf8BytesAreIgnored()
    {
        $changes = 0;
        $input = new InputWidget();
        $input->onChange(static function () use (&$changes) {
            ++$changes;
        });
        $input->handleInput('a');
        $input->handleInput("\xff");
        $input->handleInput("\xc3");
        $input->handleInput("\xe9b");

        $this->assertSame('ab', $input->getValue());
        $this->assertSame(2, $changes);
    }

    #[DataProvider('utf8DeletionProvider')]
    public function testUtf8Deletion(string $initial, string $expected)
    {
        $widget = new InputWidget();
        $widget->setValue($initial);
        $widget->handleInput("\x7f");
        $this->assertSame($expected, $widget->getValue());
        $this->assertValidUtf8($widget->getValue());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function utf8DeletionProvider(): iterable
    {
        yield 'latin accent' => ['café', 'caf'];
        yield 'multiple accents' => ['café naïve', 'café naïv'];
        yield 'emoji' => ['hello👋', 'hello'];
        yield 'japanese' => ['日本', '日'];
        yield 'chinese' => ['中文', '中'];
        yield 'korean' => ['한글', '한'];
        yield 'mixed latin+emoji' => ['hi👋bye', 'hi👋by'];
        yield 'mixed scripts' => ['café日本', 'café日'];
    }

    /**
     * Regression: render() used single-byte array access to extract the cursor
     * character, splitting multi-byte UTF-8 characters.
     *
     * @see https://github.com/fabpot/into-the-void/issues/268
     */
    public function testRenderDoesNotSplitMultiByteCharacterAtCursor()
    {
        $input = new InputWidget();
        $input->setValue('café');

        // Cursor is at end (byte offset 5), move left to land on 'é'
        $input->handleInput("\x1b[D"); // Left arrow

        $lines = $input->render(new RenderContext(40, 24));
        $stripped = AnsiUtils::stripAnsiCodes($lines[0]);

        // The rendered line must contain valid UTF-8 (no broken bytes)
        $this->assertValidUtf8($stripped, 'Rendered line contains invalid UTF-8');
        // 'é' should appear intact, not split into broken bytes
        $this->assertStringContainsString('é', $stripped);
    }

    /**
     * @see https://github.com/fabpot/into-the-void/issues/268
     */
    public function testRenderDoesNotSplitEmojiAtCursor()
    {
        $input = new InputWidget();
        $input->setValue('hi👋');

        // Cursor is at end, move left to land on the emoji
        $input->handleInput("\x1b[D"); // Left arrow

        $lines = $input->render(new RenderContext(40, 24));
        $stripped = AnsiUtils::stripAnsiCodes($lines[0]);

        $this->assertValidUtf8($stripped, 'Rendered line contains invalid UTF-8');
        $this->assertStringContainsString('👋', $stripped);
    }

    public function testRenderScrollingWithCJKCharacters()
    {
        $input = new InputWidget();
        // CJK characters are 2 columns wide each; 10 chars = 20 columns display width
        $input->setValue('日本語漢字中文韓國語言');

        // Render with width 12 (prompt "> " = 2 cols, available = 10)
        // Only 5 CJK chars fit (5 × 2 = 10 columns)
        $lines = $input->render(new RenderContext(12, 24));
        $stripped = AnsiUtils::stripAnsiCodes($lines[0]);

        $this->assertValidUtf8($stripped, 'Rendered line contains invalid UTF-8');
        $this->assertSame(12, AnsiUtils::visibleWidth($lines[0]));
    }

    public function testRenderWithPromptWiderThanAvailableColumns()
    {
        // When prompt is wider than available columns, it should be truncated
        // to the column width, not returned verbatim.
        $input = new InputWidget();
        $input->setPrompt('This prompt is way too long to fit: ');
        $input->setValue('hidden');

        $columns = 10;
        $lines = $input->render(new RenderContext($columns, 24));

        $this->assertCount(1, $lines);
        $this->assertSame($columns, AnsiUtils::visibleWidth($lines[0]));
        // The truncated prompt should be a prefix of the original
        $stripped = AnsiUtils::stripAnsiCodes($lines[0]);
        $this->assertStringStartsWith('This', $stripped);
    }

    public function testRenderWithPromptWiderThanAvailableColumnsEmptyPrompt()
    {
        $input = new InputWidget();
        $input->setPrompt('');
        $input->setValue('hello');

        $lines = $input->render(new RenderContext(5, 24));

        $this->assertCount(1, $lines);
        $this->assertSame(5, AnsiUtils::visibleWidth($lines[0]));
    }

    public function testRenderScrollingWithMixedWidthCharacters()
    {
        $input = new InputWidget();
        // Mix of ASCII (1 col), accented (1 col), CJK (2 col), emoji (2 col)
        $input->setValue('café日本👋hello世界🎉test');

        // Move cursor to middle
        $input->handleInput("\x01"); // Home
        for ($i = 0; $i < 6; ++$i) {
            $input->handleInput("\x1b[C"); // Right arrow
        }

        $lines = $input->render(new RenderContext(15, 24));
        $stripped = AnsiUtils::stripAnsiCodes($lines[0]);

        $this->assertValidUtf8($stripped, 'Rendered line contains invalid UTF-8');
        $this->assertLessThanOrEqual(15, AnsiUtils::visibleWidth($lines[0]));
    }

    #[DataProvider('provideCursorInScrolledValue')]
    public function testRenderKeepsTheCursorVisible(string $value, int $leftMoves, int $columns, string $expected)
    {
        $input = new InputWidget();
        $input->setPrompt('');
        $input->setValue($value);
        $input->setFocused(true);
        for ($i = 0; $i < $leftMoves; ++$i) {
            $input->handleInput("\x1b[D");
        }

        $this->assertSame([$expected], $input->render(new RenderContext($columns, 24)));
    }

    public static function provideCursorInScrolledValue(): iterable
    {
        $marker = AnsiUtils::cursorMarker();

        yield 'end' => ['abcdefghij', 0, 5, 'ghij'.$marker.' '];
        yield 'one before the end' => ['abcdefghij', 1, 5, 'fghi'.$marker.'j'];
        yield 'half a field before the end' => ['abcdefghij', 2, 5, 'gh'.$marker.'ij '];
        yield 'middle' => ['abcdefghij', 5, 5, 'de'.$marker.'fgh'];
        yield 'start' => ['abcdefghij', 10, 5, $marker.'abcde'];
        yield 'end of a value as wide as the field' => ['abcde', 0, 5, 'bcde'.$marker.' '];
        yield 'middle of a value that fits' => ['abc', 2, 10, 'a'.$marker.'bc       '];
        yield 'multibyte character before the cursor' => ['aéb', 1, 3, 'é'.$marker.'b '];
        yield 'end of a long Unicode value' => ['abcdefghij世界尾', 0, 6, '界尾'.$marker.'  '];
        yield 'tab' => ["a\tb", 0, 10, "a\tb".$marker.'     '];
    }

    public function testPastedEscapeSequencesAreStripped()
    {
        $input = new InputWidget();
        $input->handleInput("\x1b[200~before\x1b]0;title\x07\x1b[31mafter\x1b[201~");

        $this->assertSame('before]0;title[31mafter', $input->getValue());
        $this->assertStringNotContainsString("\x1b", $input->getValue());
        $this->assertStringNotContainsString("\x07", $input->getValue());
        $this->assertStringNotContainsString("\x1b", $input->render(new RenderContext(80, 24))[0]);
    }

    public function testPastedCtrlLetterKeysAreDecodedBeforeBeingRemoved()
    {
        $input = new InputWidget();
        $input->handleInput("\x1b[200~a\x1b[106;5ub\x1b[201~");

        $this->assertSame('ab', $input->getValue());
    }

    public function testPastedNewlinesAndControlBytesAreRemoved()
    {
        $input = new InputWidget();
        $input->handleInput("\x1b[200~a\r\nb\x00c\x1b[201~");

        $this->assertSame('abc', $input->getValue());
    }

    public function testSetValueRemovesNewlines()
    {
        $input = new InputWidget();
        $input->setValue("a\nb\r\nc\rd");

        $this->assertSame('abcd', $input->getValue());
        $this->assertCount(1, $input->render(new RenderContext(80, 24)));
    }

    public function testPasteThatSanitizesToNothingIsIgnored()
    {
        $changes = 0;
        $input = new InputWidget();
        $input->onChange(static function () use (&$changes) {
            ++$changes;
        });
        $input->handleInput("\x1b[200~\x1b[201~");
        $input->handleInput("\x1b[200~\n\x1b[201~");

        $this->assertSame('', $input->getValue());
        $this->assertSame(0, $changes);
    }

    public function testEmptyInputChunkIsIgnored()
    {
        $changes = 0;
        $input = new InputWidget();
        $input->setValue('hello');
        $input->onChange(static function () use (&$changes) {
            ++$changes;
        });

        $input->handleInput('');

        $this->assertSame('hello', $input->getValue());
        $this->assertSame(0, $changes, 'An empty chunk is not a keystroke.');
    }

    public function testPlaceholderIsDrawnWhileTheValueIsEmpty()
    {
        $input = new InputWidget()->setPlaceholder("Your\nname");
        $this->assertSame('Your name', $input->getPlaceholder(), 'On one line.');
        $this->assertSame('> Your name', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
        $this->assertSame('> Your', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(6, 1))[0])), 'Cut to the room.');

        $input->setValue('Ann');
        $this->assertSame('> Ann', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
        $this->assertSame('', new InputWidget()->getPlaceholder());
    }

    public function testPlaceholderIsStyledByItsElement()
    {
        $tui = new Tui(null, new VirtualTerminal(40, 3));
        $tui->add($input = new InputWidget()->setPlaceholder('hint'));

        // Gray by default
        $this->assertStringContainsString("\x1b[90mhint", $input->render(new RenderContext(40, 1))[0]);
    }

    public function testPlaceholderAndMaskAreRedrawnWhenTheyChange()
    {
        $input = new InputWidget();
        $revision = $input->getRenderRevision();

        $input->setPlaceholder('hint');
        $this->assertSame(++$revision, $input->getRenderRevision());
        $input->setPlaceholder('hint');
        $this->assertSame($revision, $input->getRenderRevision());

        $input->setMasked();
        $this->assertSame(++$revision, $input->getRenderRevision());
        $input->setMasked();
        $this->assertSame($revision, $input->getRenderRevision());
    }

    public function testReadOnlyInputIgnoresEdits()
    {
        $input = new InputWidget()->setValue('abc')->setReadOnly();
        $changes = 0;
        $input->onChange(static function () use (&$changes) { ++$changes; });

        // Deleting backward at the end, forward at the start
        foreach (['x', "\x7f", "\x17", "\x15", "\x1b[200~pasted\x1b[201~", "\x1b[H", "\x1b[3~", "\x0b"] as $key) {
            $input->handleInput($key);
        }
        $this->assertSame('abc', $input->getValue());
        $this->assertSame(0, $changes);
        $this->assertTrue($input->isReadOnly());

        $input->handleInput("\x1b[F"); // End
        $input->handleInput("\x1b[D"); // Left
        $submitted = null;
        $input->onSubmit(static function (SubmitEvent $event) use (&$submitted) { $submitted = $event->getValue(); });
        $input->handleInput("\r");
        $this->assertSame('abc', $submitted);

        $input->setReadOnly(false);
        $input->handleInput('x');
        $this->assertSame('abxc', $input->getValue());
    }

    public function testMaxLengthLimitsTypingAndPasting()
    {
        $input = new InputWidget()->setMaxLength(4);
        foreach (['a', 'b', 'c'] as $key) {
            $input->handleInput($key);
        }
        $input->handleInput("\x1b[200~défg\x1b[201~");
        $this->assertSame('abcd', $input->getValue(), 'A paste is cut to the room left.');
        $input->handleInput('e');
        $this->assertSame('abcd', $input->getValue());
        $this->assertSame(4, $input->getMaxLength());

        $input->setValue('longer than four');
        $this->assertSame('longer than four', $input->getValue(), 'setValue() is not limited.');
        $input->handleInput("\x7f");
        $this->assertSame('longer than fou', $input->getValue(), 'Deleting still works past the limit.');
        $input->handleInput("\u{308}");
        $input->handleInput('x');
        $this->assertSame("longer than fou\u{308}", $input->getValue(), 'Only what does not add a character is typed past the limit.');

        $input = new InputWidget()->setMaxLength(2);
        $input->handleInput('é');
        $input->handleInput('日');
        $input->handleInput('x');
        $this->assertSame('é日', $input->getValue(), 'Counted in characters, not bytes.');
    }

    public function testMaskedInputDrawsBullets()
    {
        $input = new InputWidget()->setMasked()->setValue('sécret');
        $this->assertSame('> ••••••', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
        $this->assertSame('sécret', $input->getValue());
        $this->assertTrue($input->isMasked());

        $input->setMasked(false);
        $this->assertSame('> sécret', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
    }

    public function testMaskedValueScrollsByItsBullets()
    {
        $input = new InputWidget()->setMasked()->setValue('abcdefghijklmnopqrst');
        $this->assertSame('> ••••••• ', AnsiUtils::stripAnsiCodes($input->render(new RenderContext(10, 1))[0]));

        $input->handleInput("\x1b[D");
        $input->handleInput("\x1b[D");
        $input->handleInput("\x1b[D");
        $this->assertSame('> ••••••••', AnsiUtils::stripAnsiCodes($input->render(new RenderContext(10, 1))[0]));
    }

    public function testMaxLengthCountsCharactersNotCodePoints()
    {
        $input = new InputWidget()->setMaxLength(2);
        $input->handleInput("\x1b[200~👨‍👩‍👧e\u{301}x\x1b[201~");
        $this->assertSame("👨‍👩‍👧e\u{301}", $input->getValue(), 'A family emoji and an accented e, whole.');
    }

    public function testPlaceholderKeepsTheLineWidth()
    {
        $input = new InputWidget()->setPrompt('')->setPlaceholder('日本')->setFocused(true);

        foreach (['', '日', '日', '日本', '日本'] as $i => $expected) {
            $line = $input->render(new RenderContext($i + 1, 1))[0];
            $this->assertStringStartsWith(AnsiUtils::cursorMarker(CursorShape::Block), $line);
            $this->assertSame($i + 1, AnsiUtils::visibleWidth($line));
            $this->assertSame($expected, rtrim(AnsiUtils::stripAnsiCodes($line)));
        }
    }

    public function testMaxLengthLetsAnAccentCombineWithTheCharacterBeforeIt()
    {
        $input = new InputWidget()->setMaxLength(2);
        foreach (['a', 'e', "\u{301}", 'x'] as $key) {
            $input->handleInput($key);
        }

        $this->assertSame("ae\u{301}", $input->getValue());
    }

    public function testMaxLengthCutsAPasteInTheMiddleOfTheValue()
    {
        $input = new InputWidget()->setValue('ad')->setMaxLength(4);
        $input->handleInput("\x1b[D");
        $input->handleInput("\x1b[200~b\nce\x1b[201~");
        $this->assertSame('abcd', $input->getValue());

        $input->handleInput('x');
        $this->assertSame('abcd', $input->getValue());
        $input->setMaxLength(\PHP_INT_MAX)->handleInput('x');
        $this->assertSame('abcxd', $input->getValue());
        $input->setMaxLength(0)->setValue('')->handleInput('x');
        $this->assertSame('', $input->getValue());
    }

    public function testMaskedInputDrawsOneColumnPerCharacter()
    {
        $input = new InputWidget()->setPrompt('')->setMasked()->setFocused(true)->setValue("日e\u{301}👨‍👩‍👧x");
        $marker = AnsiUtils::cursorMarker(CursorShape::Block);
        $this->assertSame('••••'.$marker.'  ', $input->render(new RenderContext(6, 1))[0]);

        $input->handleInput("\x1b[D");
        $input->handleInput("\x1b[D");
        $this->assertSame('••'.$marker.'••  ', $input->render(new RenderContext(6, 1))[0]);
        $this->assertSame($marker.'•', $input->render(new RenderContext(1, 1))[0]);
        $this->assertSame('•'.$marker.'•', $input->render(new RenderContext(2, 1))[0]);
    }

    public function testMaskedInputDoesNotRevealItsWords()
    {
        $input = new InputWidget()->setMasked()->setFocused(true)->setValue('correct horse');
        $marker = AnsiUtils::cursorMarker(CursorShape::Block);
        $input->handleInput("\x1bb");
        $this->assertStringContainsString('> '.$marker.str_repeat('•', 13), $input->render(new RenderContext(40, 1))[0]);
        $input->handleInput("\x1bf");
        $this->assertStringContainsString('> '.str_repeat('•', 13).$marker, $input->render(new RenderContext(40, 1))[0]);
        $input->handleInput("\x17");
        $this->assertSame('', $input->getValue());
    }

    public function testSuggestionIsDrawnAfterTheCursorAndTakenWithTab()
    {
        $input = new InputWidget()->setFocused(true)->setSuggestions(['admin', "Al\nice", 'Alicia']);
        $changes = [];
        $input->onChange(static function (ChangeEvent $event) use (&$changes) { $changes[] = $event->getValue(); });
        $input->handleInput('a');
        $input->handleInput('l');

        $this->assertSame(['admin', 'Al ice', 'Alicia'], $input->getSuggestions());
        $this->assertSame(' ice', $input->getCompletion());
        $input->setSuggestions(['admin', 'Alice', 'Alicia']);
        $this->assertSame('ice', $input->getCompletion());
        $this->assertSame('> al'.AnsiUtils::cursorMarker(CursorShape::Block)."\x1b[90mice\x1b[39m   ", $input->render(new RenderContext(10, 1))[0]);
        $this->assertSame('al', $input->getValue());

        $input->handleInput("\t");
        $this->assertSame('Alice', $input->getValue());
        $this->assertSame(['a', 'al', 'Alice'], $changes);
        $this->assertNull($input->getCompletion());
    }

    public function testSuggestionIsTakenWithTheKittyTabKey()
    {
        $input = new InputWidget()->setSuggestions(['admin'])->setValue('a');
        $input->handleInput("\x1b[9u");

        $this->assertSame('admin', $input->getValue());
    }

    public function testRightTakesTheSuggestionAtTheEndOnly()
    {
        $input = new InputWidget()->setFocused(true)->setSuggestions(['admin'])->setValue('ad');
        $input->handleInput("\x1b[D");
        $this->assertSame('> ad', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
        $input->handleInput("\x1b[C");
        $this->assertSame('ad', $input->getValue());
        $input->handleInput("\x1b[C");
        $this->assertSame('admin', $input->getValue());
    }

    public function testSuggestionIsNotDrawnWithoutTheFocus()
    {
        $input = new InputWidget()->setSuggestions(['admin'])->setValue('ad');

        $this->assertSame('> ad', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
    }

    public function testMaskedAndReadOnlyInputsSuggestNothing()
    {
        $input = new InputWidget()->setFocused(true)->setSuggestions(['secret'])->setValue('se')->setMasked();
        $this->assertNull($input->getCompletion());
        $this->assertSame('> ••', rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));

        $input->setMasked(false)->setReadOnly();
        $this->assertNull($input->getCompletion());
        $input->handleInput("\t");
        $input->handleInput("\x1b[C");
        $this->assertSame('se', $input->getValue());
    }

    public function testSuggestionsPastTheMaxLengthAreSkipped()
    {
        $input = new InputWidget()->setMaxLength(5)->setSuggestions(['symfony', 'sync'])->setValue('sy');

        $this->assertSame('nc', $input->getCompletion());
    }

    public function testSuggestionDoesNotSplitACharacter()
    {
        $input = new InputWidget()->setSuggestions(["e\u{301}cole", 'Straße'])->setValue('e');
        $this->assertNull($input->getCompletion());

        $input->setValue('STRASS');
        $this->assertNull($input->getCompletion());
        $input->setValue('STRA');
        $this->assertSame('ße', $input->getCompletion());
    }

    public function testSuggestionIsCutToTheWidth()
    {
        $input = new InputWidget()->setPrompt('')->setFocused(true)->setSuggestions(['ab日本'])->setValue('ab');

        foreach (['', '日', 'ab', 'ab日', 'ab日', 'ab日本'] as $i => $expected) {
            $line = $input->render(new RenderContext($i + 1, 1))[0];
            $this->assertSame($i + 1, AnsiUtils::visibleWidth($line));
            $this->assertSame($expected, rtrim(AnsiUtils::stripAnsiCodes($line)));
        }
    }

    public function testWidgetKeybindingsTakePrecedenceOverGlobalBindingsAndDefaults()
    {
        $tui = new Tui(null, new VirtualTerminal(), new Keybindings(['undo' => ['ctrl+u'], 'delete_to_line_start' => ['ctrl+-']]));
        $input = new InputWidget(new Keybindings(['delete_char_backward' => ['ctrl+u']]));
        $tui->add($input);
        $tui->setFocus($input);

        $input->setValue('one');
        $input->handleInput("\x15");
        $this->assertSame('on', $input->getValue());
        $input->handleInput("\x1f");
        $this->assertSame('', $input->getValue());
    }

    public function testExplicitKeybindingsTakePrecedenceOverUndoAndRedo()
    {
        $input = new InputWidget(new Keybindings(['delete_to_line_start' => ['ctrl+-', 'ctrl+shift+z']]))->setFocused(true);
        $input->setValue('one');
        $input->handleInput("\x1f");
        $this->assertSame('', $input->getValue());

        $input->setValue('two');
        $input->handleInput("\x1b[122;6u");
        $this->assertSame('', $input->getValue());
    }

    #[DataProvider('undoneEditProvider')]
    public function testUndoAndRedoRestoreTheValueAndTheCursor(string $edit, string $after)
    {
        $before = 'one tw|é';
        $marker = AnsiUtils::cursorMarker(CursorShape::Block);
        $input = new InputWidget()->setPrompt('')->setFocused(true)->setValue('one twé');
        $input->handleInput("\x1b[D");
        $changes = [];
        $input->onChange(static function (ChangeEvent $event) use (&$changes) { $changes[] = $event->getValue(); });
        $draw = static fn () => rtrim(str_replace($marker, '|', $input->render(new RenderContext(40, 1))[0]));

        $input->handleInput($edit);
        $this->assertSame($after, $draw());

        $input->handleInput("\x1f"); // Ctrl+-
        $this->assertSame($before, $draw());

        $input->handleInput("\x1b[122;6u"); // Ctrl+Shift+Z
        $this->assertSame($after, $draw());
        $this->assertSame([str_replace('|', '', $after), str_replace('|', '', $before), str_replace('|', '', $after)], $changes);

        // One step only
        $input->handleInput("\x1b[122;6u");
        $input->handleInput("\x1f");
        $input->handleInput("\x1f");
        $this->assertSame($before, $draw());
        $this->assertCount(4, $changes);
    }

    public static function undoneEditProvider(): iterable
    {
        yield 'typing' => ['日', 'one tw日|é'];
        yield 'paste' => ["\x1b[200~a\nb c\x1b[201~", 'one twab c|é'];
        yield 'Backspace' => ["\x7f", 'one t|é'];
        yield 'Delete' => ["\x1b[3~", 'one tw|'];
        yield 'Ctrl+W' => ["\x17", 'one |é'];
        yield 'Ctrl+U' => ["\x15", '|é'];
        yield 'Ctrl+K' => ["\x0b", 'one tw|'];
    }

    public function testAcceptedSuggestionIsUndoneInOneStep()
    {
        $input = new InputWidget()->setSuggestions(['Alice']);
        foreach (['a', 'l', "\t", "\x1f"] as $key) {
            $input->handleInput($key);
        }
        $this->assertSame('al', $input->getValue());

        $input->handleInput("\x1b[122;6u");
        $this->assertSame('Alice', $input->getValue());
        $input->handleInput('!');
        $this->assertSame('Alice!', $input->getValue(), 'The cursor is at the end.');
        foreach (["\x1f", "\x1f", "\x1f"] as $key) {
            $input->handleInput($key);
        }
        $this->assertSame('a', $input->getValue());
    }

    public function testEachTypedCharacterIsUndoneAndANewEditClearsTheRedo()
    {
        $input = new InputWidget();
        foreach (['a', 'b', 'c', "\x1f", "\x1f"] as $key) {
            $input->handleInput($key);
        }
        $this->assertSame('a', $input->getValue());

        $input->handleInput('d');
        $input->handleInput("\x1b[122;6u");
        $this->assertSame('ad', $input->getValue());
        $input->handleInput("\x1f");
        $input->handleInput("\x1f");
        $this->assertSame('', $input->getValue());
    }

    public function testEditsThatChangeNothingAddNoUndoStep()
    {
        $input = new InputWidget()->setMaxLength(2);
        // The last keys delete before the start, and type and paste past the maximum length
        foreach (['a', 'b', 'c', "\x1f", 'b', "\x1b[H", "\x7f", "\x17", "\x15", "\x1b[200~x\x1b[201~", 'x', "\x1f"] as $key) {
            $input->handleInput($key);
        }
        $this->assertSame('a', $input->getValue());

        // Nor do they clear the redo
        $input->handleInput("\x1b[F");
        $input->handleInput("\x1b[3~");
        $input->handleInput("\x0b");
        $input->handleInput("\x1b[122;6u");
        $this->assertSame('ab', $input->getValue());
    }

    public function testPasteAndTheKeyInTheSameChunkAreTwoUndoSteps()
    {
        $input = new InputWidget();
        $input->handleInput("\x1b[200~abc\x1b[201~d");
        $this->assertSame('abcd', $input->getValue());

        $input->handleInput("\x1f");
        $this->assertSame('abc', $input->getValue());
        $input->handleInput("\x1f");
        $this->assertSame('', $input->getValue());
    }

    public function testSetValueClearsTheUndoAndTheRedo()
    {
        $input = new InputWidget();
        foreach (['a', 'b', "\x1f"] as $key) {
            $input->handleInput($key);
        }
        $this->assertSame('a', $input->getValue());

        $input->setValue('a');
        $input->handleInput("\x1f");
        $this->assertSame('a', $input->getValue());
        $input->handleInput("\x1b[122;6u");
        $this->assertSame('a', $input->getValue());
    }

    public function testReadOnlyInputIgnoresUndoAndRedo()
    {
        $input = new InputWidget();
        foreach (['a', 'b', "\x1f"] as $key) {
            $input->handleInput($key);
        }

        $input->setReadOnly();
        $input->handleInput("\x1f");
        $this->assertSame('a', $input->getValue());
        $input->handleInput("\x1b[122;6u");
        $this->assertSame('a', $input->getValue());

        $input->setReadOnly(false)->handleInput("\x1b[122;6u");
        $this->assertSame('ab', $input->getValue());
    }

    public function testMaskedInputUndoesBehindItsBullets()
    {
        $input = new InputWidget()->setMasked()->setValue('correct horse');
        $input->handleInput("\x17");
        $this->assertSame('', $input->getValue());

        $input->handleInput("\x1f");
        $this->assertSame('correct horse', $input->getValue());
        $this->assertSame('> '.str_repeat('•', 13), rtrim(AnsiUtils::stripAnsiCodes($input->render(new RenderContext(40, 1))[0])));
    }

    public function testUndoIsNotLimitedByTheMaxLength()
    {
        $input = new InputWidget()->setValue('abcdef')->setMaxLength(2);
        $input->handleInput("\x15");
        $input->handleInput("\x1f");
        $this->assertSame('abcdef', $input->getValue());
    }

    public function testUndoStepsAreBounded()
    {
        $input = new InputWidget();
        for ($i = 0; $i < 105; ++$i) {
            $input->handleInput('x');
        }
        for ($i = 0; $i < 105; ++$i) {
            $input->handleInput("\x1f");
        }
        $this->assertSame(5, \strlen($input->getValue()));

        // Each step holds 10 MiB
        $input->setValue(str_repeat('x', $length = 10 * 1024 * 1024));
        for ($i = 0; $i < 5; ++$i) {
            $input->handleInput('x');
        }
        for ($i = 0; $i < 5; ++$i) {
            $input->handleInput("\x1f");
        }
        $this->assertSame($length + 2, \strlen($input->getValue()));

        // The last step is kept whatever its size
        $input->setValue(str_repeat('x', $length = 33 * 1024 * 1024));
        $input->handleInput('x');
        $input->handleInput("\x1f");
        $this->assertSame($length, \strlen($input->getValue()));
    }

    private function assertValidUtf8(string $value, string $message = ''): void
    {
        $this->assertTrue(mb_check_encoding($value, 'UTF-8'), $message ?: 'Value should be valid UTF-8');
    }

    /**
     * @return array{InputWidget, Tui}
     */
    private function createInputWithTui(): array
    {
        $terminal = new VirtualTerminal(80, 24);
        $tui = new Tui(terminal: $terminal);
        $input = new InputWidget();
        $tui->add($input);

        return [$input, $tui];
    }
}
