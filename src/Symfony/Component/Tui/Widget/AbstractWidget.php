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

use Symfony\Component\Tui\Event\AbstractEvent;
use Symfony\Component\Tui\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Exception\RenderException;
use Symfony\Component\Tui\Render\LineBufferInterface;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Style\DefaultStyleSheet;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Tui;

/**
 * Base widget class with lifecycle hooks and dirty tracking.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class AbstractWidget
{
    private int $renderRevision = 0;
    private bool $final = false;
    private bool $transient = false;
    private ?string $id = null;
    private ?string $label = null;
    private ?AbstractWidget $parent = null;
    private ?WidgetContext $context = null;
    private ?Style $internalStyle = null;
    private static ?StyleSheet $defaultStyleSheet = null;

    /** @var string[] */
    private array $styleClasses = [];

    /** @var array<string, true> */
    private array $states = [];

    /** @var array<class-string<AbstractEvent>, list<callable>> */
    private array $listeners = [];

    // Render cache: stores the last output of Renderer::renderWidgetLines()
    // keyed on (renderRevision, columns, rows) so unchanged widgets
    // skip style resolution, layout, chrome, and content rendering.

    private ?LineBufferInterface $renderCacheLines = null;
    private int $renderCacheRevision = -1;
    private int $renderCacheColumns = -1;
    private int $renderCacheRows = -1;

    /**
     * Commit this widget and all rendered rows above it to terminal scrollback.
     *
     * Takes effect only when the application constructs Tui with committedRegions: true.
     * Virtual terminals always use the legacy renderer.
     *
     * Rows above a finalized widget must not change afterwards: an application that changes or removes
     * them must request a full render with Tui::requestRender(true) before rendering again, which replays
     * the frame once.
     *
     * Flags are honored on widgets placed by ContainerWidget layout. Descendants
     * rendered through WidgetContext::renderWidget() or renderWidgetAt() by a composite are ignored;
     * flag the composite itself. Any overridden postRender() suppresses descendant
     * region flags; flags on the post-processed widget itself still work.
     *
     * @return $this
     */
    final public function finalize(bool $final = true): static
    {
        if ($this->final !== $final) {
            $this->final = $final;
            $this->invalidate();
        }

        return $this;
    }

    final public function isFinal(): bool
    {
        return $this->final;
    }

    /**
     * Let these live rows cover committed rows instead of pushing them into scrollback.
     *
     * Takes effect only when the application constructs Tui with committedRegions: true.
     * Virtual terminals always use the legacy renderer.
     *
     * Only removable layout rows count as transient; committed rows keep their child's outer gap lasting.
     * Horizontal containers and vertically expanded children contribute lasting rows unless that
     * container or child itself is transient. Direct children of the expanded root are not suppressed.
     *
     * Flags are honored on widgets placed by ContainerWidget layout. Descendants
     * rendered through WidgetContext::renderWidget() or renderWidgetAt() by a composite are ignored;
     * flag the composite itself. Any overridden postRender() suppresses descendant
     * region flags; flags on the post-processed widget itself still work.
     *
     * @return $this
     */
    final public function transient(bool $transient = true): static
    {
        if ($this->transient !== $transient) {
            $this->transient = $transient;
            $this->invalidate();
        }

        return $this;
    }

    final public function isTransient(): bool
    {
        return $this->transient;
    }

    /**
     * @return $this
     */
    final public function setId(string $id): static
    {
        $this->id = $id;

        return $this;
    }

    final public function getId(): ?string
    {
        return $this->id;
    }

    /**
     * Set an optional human-readable label for the widget.
     *
     * Used by parent widgets (e.g., TabsWidget) to extract metadata
     * from children added via templates.
     *
     * @return $this
     */
    final public function setLabel(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    final public function getLabel(): ?string
    {
        return $this->label;
    }

    /**
     * Find a descendant widget by ID (depth-first search).
     *
     * Searches this widget and its subtree. Returns null if not found.
     */
    final public function findById(string $id): ?self
    {
        if ($this->id === $id) {
            return $this;
        }

        if ($this instanceof ParentInterface) {
            foreach ($this->all() as $child) {
                $found = $child->findById($id);
                if (null !== $found) {
                    return $found;
                }
            }
        }

        return null;
    }

    final public function getParent(): ?self
    {
        return $this->parent;
    }

    final public function getContext(): ?WidgetContext
    {
        return $this->context;
    }

    /**
     * @return string[]
     */
    final public function getStyleClasses(): array
    {
        return $this->styleClasses;
    }

    /**
     * @param string[] $classes
     */
    final public function setStyleClasses(array $classes): void
    {
        if ($this->styleClasses !== $classes) {
            $this->styleClasses = $classes;
            $this->invalidate();
        }
    }

    /**
     * @return $this
     */
    final public function addStyleClass(string $class): static
    {
        if (!\in_array($class, $this->styleClasses, true)) {
            $this->styleClasses[] = $class;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * @return $this
     */
    final public function removeStyleClass(string $class): static
    {
        $newClasses = array_values(array_filter(
            $this->styleClasses,
            static fn (string $c) => $c !== $class,
        ));

        if ($newClasses !== $this->styleClasses) {
            $this->styleClasses = $newClasses;
            $this->invalidate();
        }

        return $this;
    }

    /**
     * Set or remove a custom state, matched by state selectors.
     *
     * A widget with the "error" state matches ":state(error)", ".field:state(error)"
     * and InputWidget::class.":state(error)". When several states match, the rules
     * of the last one set win.
     *
     * @param string $state A letter followed by letters, digits, "-" or "_"
     *
     * @return $this
     *
     * @throws InvalidArgumentException When the state is not valid
     */
    final public function setState(string $state, bool $active = true): static
    {
        if (!preg_match('/^[a-z][a-z0-9_-]*$/iD', $state)) {
            throw new InvalidArgumentException(\sprintf('The state "%s" is not valid: it must be a letter followed by letters, digits, "-" or "_".', $state));
        }

        if ($active === isset($this->states[$state])) {
            return $this;
        }

        if ($active) {
            $this->states[$state] = true;
        } else {
            unset($this->states[$state]);
        }

        $this->invalidate();

        return $this;
    }

    /**
     * Check if the widget has a custom state.
     */
    final public function hasState(string $state): bool
    {
        return isset($this->states[$state]);
    }

    /**
     * Get the active states as written in selectors: the built-in ones, then
     * the custom ones, e.g. ["focus", "state(error)"].
     *
     * @return string[]
     */
    final public function getStateFlags(): array
    {
        $flags = [];

        if (null === $this->parent) {
            $flags[] = 'root';
        }

        if ($this instanceof FocusableInterface && $this->isFocused()) {
            $flags[] = 'focus';
        }

        if ($this instanceof FocusableInterface && $this->isDisabled()) {
            $flags[] = 'disabled';
        }

        foreach ($this->states as $state => $_) {
            $flags[] = 'state('.$state.')';
        }

        return $flags;
    }

    final public function invalidate(): void
    {
        ++$this->renderRevision;
        $this->renderCacheLines = null;

        if ($this->parent instanceof ContainerWidget) {
            // The container notes which child changed, to tell whether rows it skipped still hold.
            $this->parent->onChildInvalidated($this);
        } elseif (null !== $this->parent) {
            $this->parent->invalidate();
        }
    }

    final public function getRenderRevision(): int
    {
        return $this->renderRevision;
    }

    /**
     * @internal
     */
    final public function attach(?self $parent, WidgetContext $context): void
    {
        $this->parent = $parent;
        $this->context = $context;

        if ($this instanceof ParentInterface) {
            // detach() unlinked the descendants from their parents, so their changes since then did not invalidate this widget
            ++$this->renderRevision;
        }

        if ($this instanceof FocusableInterface) {
            $context->getFocusManager()->add($this);
        }

        $this->onAttach($context);
    }

    /**
     * @internal
     */
    final public function detach(): void
    {
        $context = $this->context;

        if (null !== $context && $this instanceof FocusableInterface) {
            $context->getFocusManager()->remove($this);
        }

        // The listeners stay. They live on this widget and are dispatched
        // from it, so there is nothing registered elsewhere to unwind, and
        // dropping them silently unhooks the callbacks a caller registered
        // on a widget it still holds and may add back. Releasing one is the
        // caller's call to make, through off().
        $this->onDetach();
        $this->parent = null;
        $this->context = null;
    }

    /**
     * @return $this
     */
    final public function setStyle(?Style $style): static
    {
        if ($this->internalStyle !== $style) {
            $this->internalStyle = $style;
            $this->invalidate();
        }

        return $this;
    }

    final public function getStyle(): ?Style
    {
        return $this->internalStyle;
    }

    /**
     * Collect and return an escape sequence the terminal must process when
     * this widget is removed from the tree, and reset the associated state.
     *
     * The {@see WidgetTree} calls this just before detaching the widget and
     * writes the returned data to the terminal. Override this in widgets
     * that allocate terminal-side resources (e.g. Kitty image data).
     *
     * Implementations should clear any resource IDs they return sequences
     * for, so a second call is a no-op.
     *
     * The default implementation returns an empty string (no cleanup needed).
     */
    public function collectTerminalCleanupSequence(): string
    {
        return '';
    }

    /**
     * Check if this widget has any local listeners for the given event type.
     *
     * @param class-string<AbstractEvent> $eventClass
     */
    final public function hasListeners(string $eventClass): bool
    {
        return isset($this->listeners[$eventClass]) && $this->listeners[$eventClass];
    }

    /**
     * Register a listener for a specific event type on this widget.
     *
     * The listener is only called when this specific widget dispatches the event.
     * Listeners are stored locally on the widget and live as long as it does:
     * taking the widget out of the tree and adding it back keeps them. Use
     * {@see off()} to release one.
     *
     * @param class-string<AbstractEvent> $eventClass The event class to listen for
     * @param callable                    $listener   The listener to invoke
     *
     * @return $this
     */
    final public function on(string $eventClass, callable $listener): static
    {
        $this->listeners[$eventClass][] = $listener;

        return $this;
    }

    /**
     * Remove listeners registered on this widget for a specific event type.
     *
     * Passing a listener removes every registration of it, comparing by
     * identity: the callable has to be the one that was passed to {@see on()},
     * which for an inline closure means the same instance. First-class
     * callables of the same method on the same object do match. Passing no
     * listener removes every listener the widget holds for the event class.
     *
     * @param class-string<AbstractEvent> $eventClass The event class to stop listening for
     * @param callable|null               $listener   The listener to remove, or null for all of them
     *
     * @return $this
     */
    final public function off(string $eventClass, ?callable $listener = null): static
    {
        if (null === $listener) {
            unset($this->listeners[$eventClass]);

            return $this;
        }

        $remaining = [];
        foreach ($this->listeners[$eventClass] ?? [] as $registered) {
            if ($registered !== $listener && !($listener instanceof \Closure && $registered == $listener)) {
                $remaining[] = $registered;
            }
        }

        if ($remaining) {
            $this->listeners[$eventClass] = $remaining;
        } else {
            unset($this->listeners[$eventClass]);
        }

        return $this;
    }

    /**
     * Return the cached render output if still valid.
     *
     * The cache is keyed on (renderRevision, columns, rows). A cache hit
     * means the widget's state and available dimensions have not changed
     * since the last render, so the Renderer can skip the entire pipeline
     * (style resolution, layout, chrome, content rendering).
     *
     * @internal Used by the Renderer
     *
     * @return LineBufferInterface|null Cached lines, or null on miss
     */
    final public function getRenderCache(int $columns, int $rows): ?LineBufferInterface
    {
        if ($this->renderCacheRevision === $this->getRenderRevision()
            && $this->renderCacheColumns === $columns
            && $this->renderCacheRows === $rows
        ) {
            return $this->renderCacheLines;
        }

        return null;
    }

    /**
     * Store the render output for future cache lookups.
     *
     * @internal Used by the Renderer
     */
    final public function setRenderCache(LineBufferInterface $lines, int $columns, int $rows): void
    {
        $this->renderCacheLines = $lines;
        $this->renderCacheRevision = $this->getRenderRevision();
        $this->renderCacheColumns = $columns;
        $this->renderCacheRows = $rows;
    }

    /**
     * Clear the render cache without changing the render revision.
     *
     * Used by the layout engine to force a re-render for position tracking
     * after the measurement pass has already cached the output.
     *
     * @internal Used by the LayoutEngine
     */
    final public function clearRenderCache(): void
    {
        $this->renderCacheLines = null;
    }

    /**
     * Lifecycle hook: override to sync state before rendering.
     *
     * Called before the Renderer renders this widget, including when its own
     * render cache is valid. Use it to update child widget content, manage
     * overlays, or perform other pre-render state updates. Keep it lightweight;
     * heavy work should be guarded by dirty checks.
     *
     * This is not a per-frame tick: when an ancestor's cached subtree is reused,
     * this widget is not visited at all; nor is a child of a vertical container
     * whose rows all reached the scrollback, on a frame that keeps them there.
     * Use {@see ScheduledTickTrait} for work that must run on every frame.
     */
    public function beforeRender(): void
    {
    }

    /**
     * Render the widget content into terminal lines.
     *
     * The returned lines represent the widget's visual content, one array
     * element per terminal row. The Renderer calls this method with a
     * context whose dimensions already exclude chrome (padding, border).
     *
     * ## Contract
     *
     * - Lines MAY contain ANSI escape sequences for styling
     * - Lines MUST NOT exceed `$context->getColumns()` in visible width
     * - Lines MUST NOT contain newline characters (each element is one row)
     * - Empty strings are valid (blank rows)
     * - Image protocol sequences (Kitty/iTerm2) are exempt from the width constraint
     *
     * The Renderer validates the width constraint and throws a
     * {@see RenderException} if any line exceeds
     * the available columns.
     *
     * @return string[] One element per terminal row
     */
    abstract public function render(RenderContext $context): array;

    /**
     * Post-process the widget's finished lines, chrome included.
     *
     * The Renderer calls this with the fully rendered box: content, padding,
     * border and background are already applied. Override it to rewrite the
     * box as a whole, e.g. to paint a layer under it, dim it or mask it,
     * something render() cannot do because chrome is applied after it.
     *
     * The result is cached with the render, so a widget that animates its
     * post-processing must call invalidate() to produce a new frame.
     *
     * The width contract of render() applies to the returned lines too.
     *
     * @param list<string> $lines One element per terminal row
     *
     * @return list<string>
     */
    public function postRender(array $lines, RenderContext $context): array
    {
        return $lines;
    }

    /**
     * Makes a widget a child of this one, so it takes part in the render tree.
     *
     * Call it from a widget that owns other widgets, once the child is stored.
     * It is safe to call before this widget is attached itself: the child joins
     * the context along with its parent.
     */
    final protected function attachChild(self $child): void
    {
        $child->setParent($this);
        $this->getContext()?->attachChild($this, $child);
    }

    /**
     * Releases a widget previously passed to attachChild().
     */
    final protected function detachChild(self $child): void
    {
        $child->setParent(null);
        $this->getContext()?->detachChild($child);
    }

    /**
     * @internal
     */
    final protected function setParent(?self $parent): void
    {
        $this->parent = $parent;
        $this->invalidate();
    }

    protected function onAttach(WidgetContext $context): void
    {
    }

    protected function onDetach(): void
    {
    }

    /**
     * Resolve a sub-element style from the stylesheet.
     *
     * Sub-elements are parts within a widget that need independent styling
     * (e.g., "cursor", "selected", "description"). The stylesheet resolves
     * them using CSS pseudo-element syntax (::).
     *
     * Resolution order:
     * 1. FQCN::element
     * 2. .class::element
     * 3. FQCN::element:state (e.g., :focus)
     * 4. .class::element:state
     *
     * @see StyleSheet::resolveElement()
     */
    final protected function resolveElement(string $element): Style
    {
        $context = $this->getContext();
        if (null === $context) {
            return (self::$defaultStyleSheet ??= DefaultStyleSheet::create())->resolveElement($this, $element);
        }

        return $context->resolveElement($this, $element);
    }

    /**
     * Apply a sub-element style to text.
     *
     * Shorthand for `$this->resolveElement($element)->apply($text)`.
     */
    final protected function applyElement(string $element, string $text): string
    {
        if ('' === $text) {
            return $text;
        }

        return $this->resolveElement($element)->apply($text);
    }

    /**
     * Dispatch a widget event.
     *
     * Invokes per-widget listeners first (registered via {@see on()}),
     * then dispatches to the global EventDispatcher for listeners
     * registered via {@see Tui::on()}.
     *
     * Also requests a render after dispatching, since listeners typically
     * mutate UI state.
     */
    final protected function dispatch(AbstractEvent $event): void
    {
        // Per-widget listeners (no target check needed, they're already scoped)
        foreach ($this->listeners[$event::class] ?? [] as $listener) {
            $listener($event);
        }

        $this->context?->dispatch($event);
    }
}
