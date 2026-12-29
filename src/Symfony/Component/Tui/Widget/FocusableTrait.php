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

/**
 * Default implementation of the focus and disabled states for focusable widgets.
 *
 * Invalidates the widget when one of them changes. Override setFocused()
 * for custom behavior (e.g. cursor blinker management).
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
trait FocusableTrait
{
    private bool $focused = false;
    private bool $disabled = false;

    public function isFocused(): bool
    {
        return $this->focused && !$this->disabled;
    }

    /**
     * @return $this
     */
    public function setFocused(bool $focused): static
    {
        if ($this->focused !== $focused) {
            $this->focused = $focused;
            $this->invalidate();
        }

        return $this;
    }

    public function isDisabled(): bool
    {
        return $this->disabled;
    }

    /**
     * @return $this
     */
    public function setDisabled(bool $disabled = true): static
    {
        if ($this->disabled !== $disabled) {
            $this->disabled = $disabled;
            $this->invalidate();
            $this->getContext()?->requestRender();
        }

        return $this;
    }
}
