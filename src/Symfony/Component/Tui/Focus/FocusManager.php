<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Focus;

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Tui\Event\FocusEvent;
use Symfony\Component\Tui\Input\Key;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Render\RenderRequestorInterface;
use Symfony\Component\Tui\Render\WidgetRendererInterface;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\ParentInterface;

/**
 * Owns the focused-widget state and handles focus navigation.
 *
 * Default bindings: F6 (next) and Shift+F6 (previous).
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class FocusManager
{
    private const DEFAULT_BINDINGS = [
        'focus_next' => [Key::F6],
        'focus_previous' => ['shift+f6'],
    ];

    private ?AbstractWidget $focused = null;

    /** Whether the focus was asked for with setFocus(), until the widget is shown by a frame */
    private bool $explicit = false;

    /** @var array<int, FocusableInterface&AbstractWidget> */
    private array $focusables = [];

    private Keybindings $keybindings;

    /**
     * @internal constructed by the framework; access via {@see WidgetContext::getFocusManager()}
     */
    public function __construct(
        private readonly RenderRequestorInterface $renderRequestor,
        ?Keybindings $keybindings = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?WidgetRendererInterface $renderer = null,
    ) {
        $bindings = array_merge(self::DEFAULT_BINDINGS, $keybindings?->all() ?? []);
        $this->keybindings = new Keybindings($bindings, $keybindings?->getParser());
    }

    /**
     * Set the focused widget.
     *
     * Clears the focused flag on the previous widget, sets it on the
     * new one, and fires the onFocusChanged callback.
     *
     * A widget hidden by its style can be focused this way. Once shown, it
     * loses the focus like any other when it is hidden again.
     */
    public function setFocus(?AbstractWidget $widget): void
    {
        $this->changeFocus($widget, true);
    }

    /**
     * Move the focus on when the focused widget is hidden by its style and another one is visible.
     *
     * Called once per frame, as styles are only settled when rendering: widgets
     * are focused when added, often before their classes or stylesheet are set.
     *
     * @internal
     *
     * @return bool Whether the focus changed
     */
    public function refreshFocus(): bool
    {
        if (null === $this->focused || !$this->isHidden($this->focused)) {
            $this->explicit = false;

            return false;
        }

        // With nothing else to focus, the widget still gets the keys, like the ones to cancel
        if ($this->explicit || null === $next = $this->findVisible((int) array_search($this->focused, $this->focusables, true), 1)) {
            return false;
        }

        $this->changeFocus($next, false);

        return true;
    }

    /**
     * Focus the first visible widget that can be among a widget and its descendants.
     *
     * @internal
     *
     * @return bool Whether there is one
     */
    public function focusWithin(AbstractWidget $widget): bool
    {
        if ($this->isHidden($widget)) {
            return false;
        }

        if ($widget instanceof FocusableInterface) {
            $this->changeFocus($widget, false);

            return true;
        }

        if ($widget instanceof ParentInterface) {
            foreach ($widget->all() as $child) {
                if ($this->focusWithin($child)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get the currently focused widget.
     */
    public function getFocus(): ?AbstractWidget
    {
        return $this->focused;
    }

    /**
     * @return $this
     */
    public function add(FocusableInterface&AbstractWidget $widget): static
    {
        if (!\in_array($widget, $this->focusables, true)) {
            $this->focusables[] = $widget;

            if (null === $this->focused) {
                $this->changeFocus($widget, false);
            }
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function remove(FocusableInterface&AbstractWidget $widget): static
    {
        if (false !== $index = array_search($widget, $this->focusables, true)) {
            array_splice($this->focusables, $index, 1);
        }

        if ($this->focused === $widget) {
            // The next frame moves the focus on if this widget is still hidden then
            $this->changeFocus($this->focusables[0] ?? null, false);
        }

        return $this;
    }

    /**
     * @return $this
     */
    public function clear(): static
    {
        $this->focusables = [];
        $this->setFocus(null);

        return $this;
    }

    /**
     * @return FocusableInterface[]
     */
    public function all(): array
    {
        return $this->focusables;
    }

    /**
     * Register a listener for focus change events.
     *
     * @param callable(FocusEvent): void $callback
     *
     * @return $this
     */
    public function onFocusChanged(callable $callback): static
    {
        $this->eventDispatcher?->addListener(FocusEvent::class, $callback);

        return $this;
    }

    public function handleInput(string $data): bool
    {
        // Only handle focus navigation when there are multiple focusables
        if (\count($this->focusables) <= 1) {
            return false;
        }

        if ($this->keybindings->matches($data, 'focus_next')) {
            $this->focusNext();

            return true;
        }

        if ($this->keybindings->matches($data, 'focus_previous')) {
            $this->focusPrevious();

            return true;
        }

        return false;
    }

    public function focusNext(): ?FocusableInterface
    {
        if (false === $index = array_search($this->focused, $this->focusables, true)) {
            $index = -1;
        }

        if (null !== $next = $this->findVisible($index + 1, 1)) {
            $this->changeFocus($next, false);
        }

        return $next;
    }

    public function focusPrevious(): ?FocusableInterface
    {
        $index = (int) array_search($this->focused, $this->focusables, true);

        if (null !== $previous = $this->findVisible($index - 1, -1)) {
            $this->changeFocus($previous, false);
        }

        return $previous;
    }

    private function changeFocus(?AbstractWidget $widget, bool $explicit): void
    {
        $this->explicit = $explicit;

        if ($this->focused === $widget) {
            return;
        }

        $previous = $this->focused;

        if ($this->focused instanceof FocusableInterface) {
            $this->focused->setFocused(false);
        }

        $this->focused = $widget;

        if ($widget instanceof FocusableInterface) {
            $widget->setFocused(true);
        }

        $this->notifyFocusChanged($widget, $previous);
        $this->renderRequestor->requestRender();
    }

    /**
     * Go through the focusables once, from the given index, up to the first visible one.
     */
    private function findVisible(int $index, int $step): (FocusableInterface&AbstractWidget)|null
    {
        $hidden = [];
        $count = \count($this->focusables);
        for ($i = 0; $i < $count; ++$i, $index += $step) {
            $widget = $this->focusables[($index % $count + $count) % $count];
            if (!$this->isHidden($widget, $hidden)) {
                return $widget;
            }
        }

        return null;
    }

    /**
     * @param array<int, bool> $hidden The widgets already checked, as focusables often share their parents
     */
    private function isHidden(AbstractWidget $widget, array &$hidden = []): bool
    {
        $parent = $widget->getParent();

        return $hidden[spl_object_id($widget)] ??= (null !== $parent && $this->isHidden($parent, $hidden))
            || $this->renderer?->resolveStyle($widget)->getHidden();
    }

    private function notifyFocusChanged(?AbstractWidget $focused, ?AbstractWidget $previous): void
    {
        if (null === $focused || $focused === $previous) {
            return;
        }

        if (!$focused instanceof FocusableInterface) {
            return;
        }

        $this->eventDispatcher?->dispatch(new FocusEvent(
            $focused,
            $previous instanceof FocusableInterface ? $previous : null,
        ));
    }
}
