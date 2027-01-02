<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui;

use Revolt\EventLoop;
use Revolt\EventLoop\Suspension;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Tui\Event\AbstractEvent;
use Symfony\Component\Tui\Event\InputEvent;
use Symfony\Component\Tui\Event\TickEvent;
use Symfony\Component\Tui\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Focus\FocusManager;
use Symfony\Component\Tui\Input\Keybindings;
use Symfony\Component\Tui\Loop\AdaptativeTicker;
use Symfony\Component\Tui\Loop\TickRuntimeInterface;
use Symfony\Component\Tui\Loop\TickScheduler;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Render\RenderRequestorInterface;
use Symfony\Component\Tui\Render\ScreenWriter;
use Symfony\Component\Tui\Render\WidgetRect;
use Symfony\Component\Tui\Style\ColorScheme;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\Terminal;
use Symfony\Component\Tui\Terminal\TerminalInterface;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\Tui\Widget\FocusableInterface;
use Symfony\Component\Tui\Widget\WidgetTree;

/**
 * Main TUI class for managing terminal UI.
 *
 * This class orchestrates:
 * - Terminal lifecycle (start/stop)
 * - Event loop integration
 * - Focus management
 * - Input handling
 *
 * The root container is created internally.
 * Use add(), remove(), and clear() to build the widget tree.
 * Style the root via the stylesheet using the ":root" pseudo-class selector.
 *
 * Rendering is delegated to:
 * - Renderer: widget tree → lines (content generation)
 * - ScreenWriter: lines → terminal (differential output)
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class Tui implements RenderRequestorInterface, TickRuntimeInterface
{
    private ContainerWidget $root;
    private Keybindings $keybindings;
    private Renderer $renderer;
    private ScreenWriter $screenWriter;
    private WidgetTree $widgetTree;
    private FocusManager $focusManager;
    private TickScheduler $tickScheduler;
    private AdaptativeTicker $adaptativeTicker;
    private EventDispatcherInterface $eventDispatcher;
    private readonly TerminalInterface $terminal;

    /** @var (\Closure(TickEvent): mixed)|null */
    private ?\Closure $onTick = null;
    /** @var (\Closure(ColorScheme): mixed)|null */
    private ?\Closure $onColorScheme = null;
    private ?ColorScheme $colorScheme = null;

    private bool $renderRequested = false;
    private bool $running = false;
    private bool $stopped = false;
    private bool $restoresOnShutdown = false;
    private ?\Closure $signalHandler = null;
    private bool $ticking = false;
    private bool $firstFrameRendered = false;
    private ?float $lastTickAt = null;
    private ?bool $lastTickBusyHint = null;
    private int $resizeColumns = 0;
    private int $resizeRows = 0;

    /** @var Suspension<mixed>|null */
    private ?Suspension $runSuspension = null;

    /**
     * @param Renderer|null                 $renderer         @internal Override the default renderer; framework-internal use only
     *                                                        Must have been created with committedRegions: true when $committedRegions is true
     * @param EventDispatcherInterface|null $eventDispatcher  Reference dispatcher; the terminal must use the same instance
     * @param bool                          $committedRegions Enable committed/live rendering from the first frame on non-virtual terminals; cannot be changed later.
     *                                                        Rows above a finalized widget must not change afterwards: an application that changes
     *                                                        or removes them must call requestRender(true) before rendering again, which replays the frame once
     */
    public function __construct(
        ?StyleSheet $styleSheet = null,
        ?TerminalInterface $terminal = null,
        ?Keybindings $keybindings = null,
        ?FontRegistry $fontRegistry = null,
        ?Renderer $renderer = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        bool $committedRegions = false,
    ) {
        $this->eventDispatcher = $eventDispatcher ?? $terminal?->getEventDispatcher() ?? new EventDispatcher();
        $this->terminal = $terminal ?? new Terminal($this->eventDispatcher);

        if ($this->eventDispatcher !== $this->terminal->getEventDispatcher()) {
            throw new InvalidArgumentException('The terminal must use the TUI event dispatcher.');
        }
        $this->keybindings = $keybindings ?? new Keybindings();
        $this->root = new ContainerWidget();
        $this->root->expandVertically(true);
        $committedRegions = $committedRegions && !$this->terminal->isVirtual();
        $this->renderer = $renderer ?? new Renderer($styleSheet, $fontRegistry, $committedRegions);
        if ($committedRegions && !$this->renderer->isCommittedRegionsEnabled()) {
            throw new InvalidArgumentException('The renderer must be created with committedRegions: true when Tui renders committed regions.');
        }
        $this->screenWriter = new ScreenWriter($this->terminal, null, $committedRegions);

        // Share the KeyParser so Kitty protocol state is consistent
        $this->focusManager = new FocusManager(
            $this,
            keybindings: $this->keybindings,
            eventDispatcher: $this->eventDispatcher,
            renderer: $this->renderer,
        );

        $this->widgetTree = new WidgetTree($this, $this->keybindings, $this->focusManager, $this->renderer, $this->terminal, $this->eventDispatcher);
        $this->widgetTree->setRoot($this->root);
        $this->tickScheduler = new TickScheduler();
        $this->adaptativeTicker = new AdaptativeTicker($this);
    }

    /**
     * Add a child widget to the root container.
     *
     * @return $this
     */
    public function add(AbstractWidget $widget): static
    {
        $this->root->add($widget);

        return $this;
    }

    /**
     * Remove a child widget from the root container.
     *
     * @return $this
     */
    public function remove(AbstractWidget $widget): static
    {
        $this->root->remove($widget);

        return $this;
    }

    /**
     * Remove all child widgets from the root container.
     *
     * @return $this
     */
    public function clear(): static
    {
        $this->root->clear();

        return $this;
    }

    /**
     * Get all child widgets of the root container.
     *
     * @return AbstractWidget[]
     */
    public function all(): array
    {
        return $this->root->all();
    }

    /**
     * Find a widget by ID in the widget tree.
     */
    public function getById(string $id): AbstractWidget
    {
        $widget = $this->root->findById($id);

        if (null === $widget) {
            throw new InvalidArgumentException(\sprintf('No widget found with id "%s".', $id));
        }

        return $widget;
    }

    /**
     * Add a stylesheet on top of the existing ones.
     *
     * User stylesheets are merged on top of defaults (last wins for same selectors).
     *
     * @return $this
     */
    public function addStyleSheet(StyleSheet $styleSheet): static
    {
        $this->renderer->addStyleSheet($styleSheet);
        $this->widgetTree->refreshStyles();
        // The new styles can change committed rows, which only a full render writes again in the scrollback. Before the
        // first one gets there, the full render would only clear the scrollback the user had.
        $this->requestRender($this->renderer->isCommittedRegionsEnabled() && $this->firstFrameRendered && $this->screenWriter->hasScrollback());

        return $this;
    }

    /**
     * Run the main event loop using Revolt.
     *
     * This method runs the TUI using Revolt's event loop, allowing
     * async operations (like HTTP streaming) to run concurrently.
     *
     * This blocks until stop() is called.
     */
    public function run(): void
    {
        try {
            $this->start();
            $this->runSuspension = EventLoop::getSuspension();
            $this->refreshLoopDriver();

            // Block until stop() is called
            $this->runSuspension->suspend();
        } finally {
            $this->runSuspension = null;
            // Ensure terminal is restored
            $this->stop();
        }
    }

    /**
     * Start the TUI.
     */
    public function start(): void
    {
        if ($this->stopped) {
            // The terminal was handed back, so what it shows is unknown
            $this->screenWriter->restart();
        }

        $this->running = true;
        $this->stopped = false;
        $this->lastTickAt = null;
        $this->lastTickBusyHint = null;
        $this->terminal->start($this->handleInput(...), $this->handleResize(...), function (): void {
            $this->keybindings->setKittyProtocolActive(true);
        });
        $this->resizeColumns = $this->terminal->getColumns();
        $this->resizeRows = $this->terminal->getRows();
        $this->terminal->hideCursor();
        $this->queryBackgroundColor();
        $this->requestRender();

        if (!$this->restoresOnShutdown) {
            $this->restoresOnShutdown = true;
            // exit() skips the finally block of run(); the weak reference lets a TUI dropped without being stopped be collected
            $tui = \WeakReference::create($this);
            $pid = getmypid();
            register_shutdown_function(static function () use ($tui, $pid): void {
                // A forked child must not restore the terminal its parent still uses
                if (!($tui = $tui->get()) || $tui->stopped || getmypid() !== $pid) {
                    return;
                }

                try {
                    $tui->stop();
                } catch (\Throwable) {
                    // Nothing more can be done while the process exits
                }
            });
        }

        $this->watchTerminationSignals();
    }

    /**
     * Run one iteration of the TUI loop.
     * Processes scheduled tasks, rendering, and tick callback.
     */
    public function tick(): void
    {
        // Guard against re-entrant ticks. When the onTick callback suspends
        // a fiber (e.g., async file I/O via Amp), the Revolt event loop may
        // fire another repeat-timer callback while the previous tick is still
        // suspended. Without this guard, two fibers would concurrently mutate
        // the agent state machine and render to the terminal, corrupting the
        // display.
        if ($this->ticking) {
            return;
        }

        $this->ticking = true;
        $now = hrtime(true) / 1e9;
        $deltaTime = null === $this->lastTickAt ? 0.0 : max(0.0, $now - $this->lastTickAt);
        $this->lastTickAt = $now;
        $revisionBeforeTick = $this->root->getRenderRevision();

        try {
            if (!$this->stopped) {
                $this->tickScheduler->runDue();
            }
            $this->processRender();
            $this->lastTickBusyHint = $this->invokeTickCallback($deltaTime);

            if ($this->root->getRenderRevision() !== $revisionBeforeTick) {
                $this->requestRender();
            }
        } finally {
            $this->ticking = false;
            $this->refreshLoopDriver();
        }
    }

    /**
     * Stop the TUI and restore terminal state.
     */
    public function stop(): void
    {
        $this->running = false;
        $this->adaptativeTicker->stop();
        $this->lastTickAt = null;
        $this->lastTickBusyHint = null;
        $this->resumeRunSuspension();

        if ($this->stopped) {
            return;
        }
        $this->stopped = true;
        $this->unwatchTerminationSignals();

        // Move cursor to end of content
        $state = $this->screenWriter->getState();
        if ($state['line_count'] > 0) {
            // cursor_row is a zero-based index, line_count a count
            $lineDiff = $state['line_count'] - 1 - $state['cursor_row'];

            if ($lineDiff > 0) {
                $this->terminal->write("\x1b[{$lineDiff}B");
            } elseif ($lineDiff < 0) {
                $this->terminal->write("\x1b[".(-$lineDiff).'A');
            }

            $this->terminal->write("\r\n");
        }

        $this->screenWriter->restoreCursor();
        $this->terminal->showCursor();
        $this->terminal->stop();
    }

    /**
     * Check if the TUI is running.
     */
    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * @param callable(TickEvent): mixed $onTick
     *
     * Return true while active work is in progress (fast 100Hz ticking),
     * false when idle (no polling), or null/void to use fallback idle polling
     *
     * @return $this
     */
    public function onTick(?callable $onTick): static
    {
        $this->onTick = $onTick ? $onTick(...) : null;
        $this->lastTickAt = null;
        $this->lastTickBusyHint = null;
        $this->refreshLoopDriver();

        return $this;
    }

    /**
     * Asks the terminal for its background color, to choose colors that are readable on it.
     *
     * The callback is called once the terminal answers, usually after the first frame, and when the answer changes
     * after a restart. Some terminals never answer, so the default colors must be readable without it.
     *
     *     $tui->onColorScheme(static function (ColorScheme $scheme) use ($tui, $lightTheme, $darkTheme): void {
     *         $tui->addStyleSheet(ColorScheme::Light === $scheme ? $lightTheme : $darkTheme);
     *     });
     *
     * @param (callable(ColorScheme): mixed)|null $onColorScheme null to stop asking
     *
     * @return $this
     */
    public function onColorScheme(?callable $onColorScheme): static
    {
        $this->onColorScheme = null === $onColorScheme ? null : $onColorScheme(...);
        $this->colorScheme = null;

        if ($this->running) {
            $this->queryBackgroundColor();
        }

        return $this;
    }

    /**
     * Register a listener for a TUI event.
     *
     * The event class is inferred from the listener's first parameter type hint:
     *
     *     $tui->addListener(function (InputEvent $event) { ... });
     *
     * This is the primary way to react to widget and lifecycle events. All
     * events are routed through a single dispatcher.
     *
     * Use {@see AbstractEvent::getTarget()} to filter by source widget when
     * listening for a shared event type like CancelEvent.
     *
     * @param callable $listener The listener to invoke; its first parameter's type hint determines the event class
     * @param int      $priority Higher = called earlier (default 0)
     *
     * @return $this
     */
    public function addListener(callable $listener, int $priority = 0): static
    {
        $this->eventDispatcher->addListener($this->resolveEventClass($listener), $listener, $priority);

        return $this;
    }

    /**
     * @return class-string
     */
    private function resolveEventClass(callable $listener): string
    {
        $params = (new \ReflectionFunction($listener(...)))->getParameters();
        if (!$params || !($type = $params[0]->getType()) instanceof \ReflectionNamedType || $type->isBuiltin()) {
            throw new InvalidArgumentException('Cannot infer the event class: the listener\'s first parameter must have an event class type hint.');
        }

        if (!class_exists($class = $type->getName())) {
            throw new InvalidArgumentException(\sprintf('Cannot use "%s" as an event class as the class does not exist.', $class));
        }

        return $class;
    }

    /**
     * Get the event dispatcher.
     */
    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    /**
     * Get the terminal.
     */
    public function getTerminal(): TerminalInterface
    {
        return $this->terminal;
    }

    /**
     * Set the focused component.
     *
     * @return $this
     */
    public function setFocus(?AbstractWidget $component): static
    {
        $this->focusManager->setFocus($component);

        return $this;
    }

    /**
     * Returns where a widget was drawn during the last render, or null if it was not drawn.
     *
     * A widget's own render() reports the height of its content, not the row the layout gave it,
     * so it cannot place a pointer event. The renderer knows, and already exposes it; this is the
     * way through for a caller that only holds the Tui.
     *
     * With committed regions, the top row is mapped to displayed coordinates; dimensions
     * remain unchanged. Rectangles are not clipped for scrolled-out, covered or clipped content
     * and may have negative rows. Null means no layout rectangle, not viewport invisibility.
     * Legacy and virtual-terminal coordinates are unchanged.
     */
    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect
    {
        if (null === $rect = $this->renderer->getWidgetRect($widget)) {
            return null;
        }
        $row = $this->screenWriter->getDisplayedRow($rect->row);

        return $row === $rect->row ? $rect : new WidgetRect($row, $rect->col, $rect->columns, $rect->rows);
    }

    /**
     * Get the currently focused component.
     */
    public function getFocus(): ?AbstractWidget
    {
        return $this->focusManager->getFocus();
    }

    /**
     * Get the focus manager.
     */
    public function getFocusManager(): FocusManager
    {
        return $this->focusManager;
    }

    /**
     * Request a render on the next tick.
     *
     * @param bool $force If true, clear all cached state and do full re-render
     */
    public function requestRender(bool $force = false): void
    {
        if ($force) {
            $this->screenWriter->reset();
        }

        $this->renderRequested = true;
        $this->refreshLoopDriver();
    }

    /**
     * Set the scroll offset (lines from bottom).
     *
     * When the content exceeds the viewport, the viewport normally shows
     * the bottom portion. A positive scroll offset shifts the viewport
     * up by that many lines.
     * Scroll offsets are not supported with committed regions and must be zero.
     */
    public function setScrollOffset(int $offset): void
    {
        $this->screenWriter->setScrollOffset($offset);
    }

    /**
     * Schedule a repeating callback in the internal TUI scheduler.
     *
     * @internal
     *
     * @param callable(): void $callback
     */
    public function scheduleInterval(callable $callback, float $intervalSeconds): string
    {
        $id = $this->tickScheduler->schedule($callback, $intervalSeconds);

        $this->refreshLoopDriver();

        return $id;
    }

    /**
     * Cancel a callback previously registered with scheduleInterval().
     *
     * @internal
     */
    public function cancelInterval(string $id): void
    {
        $this->tickScheduler->cancel($id);
        $this->refreshLoopDriver();
    }

    /**
     * Process any pending renders.
     *
     * Called automatically by tick(). Only call this directly
     * if you are driving the loop manually instead of using run().
     */
    public function processRender(): void
    {
        // stop() has handed the terminal back, and may have been called since this tick started
        if ($this->stopped) {
            return;
        }

        if ($this->renderRequested) {
            $this->renderRequested = false;
            $columns = $this->terminal->getColumns();
            $rows = $this->terminal->getRows();
            $frame = $this->renderer->renderFrame($this->root, $columns, $rows);
            if ($this->focusManager->refreshFocus()) {
                // Render again at once, so that no frame shows the previous focus
                $this->renderRequested = false;
                $frame = $this->renderer->renderFrame($this->root, $columns, $rows);
            }

            // A widget can call stop() while it renders
            if (!$this->stopped) {
                $this->screenWriter->writeFrame($frame, $this->renderer->getCommittedLineCount(), $this->renderer->getTransientRowCount());
                $this->firstFrameRendered = true;
            }
        }
    }

    /**
     * Handle input from the terminal.
     */
    public function handleInput(string $data): void
    {
        if (null !== $this->onColorScheme && preg_match('/^\x1b\]11;(.*?)(?:\x07|\x1b\\\\)$/Ds', $data, $match)) {
            $this->handleBackgroundColor($match[1]);

            return;
        }

        $event = $this->eventDispatcher->dispatch(new InputEvent($data));
        if ($event->isPropagationStopped()) {
            return;
        }

        if ($this->focusManager->handleInput($data)) {
            return;
        }

        // Pass input to focused component
        $focused = $this->focusManager->getFocus();
        if ($focused instanceof FocusableInterface && !$focused->isDisabled()) {
            $revisionBeforeInput = $this->root->getRenderRevision();
            $focused->handleInput($data);
            if ($this->root->getRenderRevision() !== $revisionBeforeInput) {
                $this->requestRender();
            }
        }
    }

    private function invokeTickCallback(float $deltaTime): ?bool
    {
        $event = new TickEvent($deltaTime);
        $this->eventDispatcher->dispatch($event);

        if (null === $this->onTick) {
            return $event->hasBusyHint() ? $event->isBusy() : null;
        }

        $result = ($this->onTick)($event);

        if (\is_bool($result)) {
            return $result;
        }

        if ($event->hasBusyHint()) {
            return $event->isBusy();
        }

        return null;
    }

    private function queryBackgroundColor(): void
    {
        // The Linux console draws the queries it does not know
        if (null !== $this->onColorScheme && !$this->terminal->isVirtual() && 'linux' !== getenv('TERM')) {
            $this->terminal->write("\x1b]11;?\x1b\\");
        }
    }

    /**
     * @param string $color An X11 color, like "rgb:ffff/ffff/ffff", with 1 to 4 digits by channel
     */
    private function handleBackgroundColor(string $color): void
    {
        if (!preg_match('{^rgba?:([\da-f]{1,4})/([\da-f]{1,4})/([\da-f]{1,4})(?:/[\da-f]{1,4})?$}Di', $color, $channels)) {
            return;
        }

        [$red, $green, $blue] = array_map(static fn (string $channel): float => hexdec($channel) / (16 ** \strlen($channel) - 1), \array_slice($channels, 1));
        $colorScheme = 0.299 * $red + 0.587 * $green + 0.114 * $blue > 0.5 ? ColorScheme::Light : ColorScheme::Dark;

        if ($colorScheme !== $this->colorScheme) {
            $this->colorScheme = $colorScheme;
            ($this->onColorScheme)($colorScheme);
        }
    }

    private function refreshLoopDriver(): void
    {
        $this->adaptativeTicker->refresh($this->running, $this->renderRequested, $this->tickScheduler->getNextDelay(), null !== $this->onTick, $this->lastTickBusyHint);
    }

    private function resumeRunSuspension(): void
    {
        if (null === $this->runSuspension) {
            return;
        }

        $suspension = $this->runSuspension;
        $this->runSuspension = null;
        $suspension->resume(null);
    }

    private function handleResize(): void
    {
        $columns = $this->terminal->getColumns();
        $rows = $this->terminal->getRows();
        $heightOnly = $columns === $this->resizeColumns && $rows !== $this->resizeRows;
        $previousRows = $this->resizeRows;
        $unchanged = $columns === $this->resizeColumns && $rows === $previousRows;
        $this->resizeColumns = $columns;
        $this->resizeRows = $rows;

        // Termux changes the height whenever its software keyboard shows or hides, and a full repaint each time would replay all the content.
        // Multiplexers inherit TERMUX_VERSION but move rows their own way on shrink (tmux deletes the rows below the cursor), so they are excluded.
        if ($heightOnly && false !== getenv('TERMUX_VERSION') && false === getenv('TMUX') && false === getenv('STY') && false === getenv('ZELLIJ')) {
            $this->screenWriter->followTermuxHeightChange($previousRows, $rows);
            $this->requestRender();

            return;
        }

        // Multiplexers (dtach, tmux) send SIGWINCH on reattach, when the previous screen content cannot be trusted, even at an unchanged size.
        if ($unchanged) {
            // Nothing moved: the rows on the screen are written again where they are, without replaying committed rows
            $this->screenWriter->repaintScreen();
            $this->requestRender();

            return;
        }

        // A resize forces a full repaint
        $this->requestRender(true);
    }

    /**
     * Restores the terminal when a signal ends the process, which skips the shutdown functions.
     */
    private function watchTerminationSignals(): void
    {
        if (null !== $this->signalHandler || $this->terminal->isVirtual() || !\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            return;
        }

        $tui = \WeakReference::create($this);
        $pid = getmypid();
        $this->signalHandler = $handler = static function (int $signal) use ($tui, $pid, &$handler): void {
            if ($handler !== pcntl_signal_get_handler($signal)) {
                // Called by the handler that replaced this one, which decides what happens
                return;
            }

            try {
                // A forked child must not restore the terminal its parent still uses
                if (getmypid() === $pid) {
                    $tui->get()?->stop();
                }
            } finally {
                // End like without this handler, with the same status for the parent process
                pcntl_signal($signal, \SIG_DFL);
                posix_kill(getmypid(), $signal);
            }
        };

        foreach ([\SIGHUP, \SIGINT, \SIGQUIT, \SIGTERM] as $signal) {
            // The application may handle the signal itself, or ignore it
            if (\SIG_DFL === pcntl_signal_get_handler($signal)) {
                pcntl_signal($signal, $this->signalHandler);
            }
        }

        // The event loop only dispatches signals between two callbacks, so one that never returns could not be ended
        pcntl_async_signals(true);
    }

    private function unwatchTerminationSignals(): void
    {
        if (null === $this->signalHandler) {
            return;
        }

        foreach ([\SIGHUP, \SIGINT, \SIGQUIT, \SIGTERM] as $signal) {
            if ($this->signalHandler === pcntl_signal_get_handler($signal)) {
                pcntl_signal($signal, \SIG_DFL);
            }
        }

        $this->signalHandler = null;
    }
}
