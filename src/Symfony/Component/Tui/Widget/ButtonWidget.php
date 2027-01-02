<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Widget;

use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Event\PressEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\Util\StringUtils;

/**
 * Button that runs an action when it is pressed with Enter or Space.
 *
 * The `text` element is the whole button, brackets included. Brackets show that
 * it is a button on terminals without colors.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ButtonWidget extends AbstractWidget implements FocusableInterface
{
    use FocusableTrait;
    use KeybindingsTrait;

    private string $text;

    public function __construct(string $text)
    {
        $this->text = StringUtils::singleLine($text);
    }

    public function getText(): string
    {
        return $this->text;
    }

    /**
     * @return $this
     */
    public function setText(string $text): static
    {
        $text = StringUtils::singleLine($text);

        if ($this->text !== $text) {
            $this->text = $text;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * @param callable(PressEvent): void $callback
     *
     * @return $this
     */
    public function onPress(callable $callback): static
    {
        return $this->on(PressEvent::class, $callback);
    }

    public function handleInput(string $data): void
    {
        if (null !== $this->onInput && ($this->onInput)($data)) {
            return;
        }

        if ($this->getKeybindings()->matches($data, 'press')) {
            $this->dispatch(new PressEvent($this));
        }
    }

    public function render(RenderContext $context): array
    {
        $columns = $context->getColumns();
        // When there is room, the text is cut rather than the brackets
        $button = '[ '.AnsiUtils::truncateToWidth($this->text, max(1, $columns - 4), '…').' ]';

        return [AnsiUtils::truncateToWidth($this->applyElement('text', $button), $columns, '')];
    }

    /**
     * @return array<string, string[]>
     */
    protected static function getDefaultKeybindings(): array
    {
        return [
            'press' => [Key::ENTER, Key::SPACE],
        ];
    }
}
