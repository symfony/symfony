<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\SignalRegistry;

use Symfony\Component\Console\Exception\RuntimeException;

final class SignalRegistry
{
    /**
     * The value of \SIGINT, which is not defined without the "pcntl" extension.
     */
    private const SIGINT = 2;

    /**
     * The handler called on Ctrl+C and Ctrl+Break on Windows, where PHP cannot tell which one is registered.
     *
     * @var callable|null
     */
    private static mixed $windowsHandler = null;

    private static ?\Closure $windowsCtrlHandler = null;

    /**
     * @var array<int, array<callable>>
     */
    private array $signalHandlers = [];

    /**
     * @var array<array<int, array<callable>>>
     */
    private array $stack = [];

    /**
     * @var array<int, callable|int|string>
     */
    private array $originalHandlers = [];

    private bool $alarmScheduled = false;

    public function __construct()
    {
        if (\function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }
    }

    public function register(int $signal, callable $signalHandler): void
    {
        if (!self::isSupported($signal)) {
            throw new RuntimeException(\sprintf('Signal "%d" is not supported. Make sure that the "pcntl" extension is installed and that "pcntl_*" functions are not disabled by your php.ini\'s "disable_functions" directive.', $signal));
        }

        $previous = self::getHandler($signal);

        if (!isset($this->originalHandlers[$signal])) {
            $this->originalHandlers[$signal] = $previous;
        }

        if (!isset($this->signalHandlers[$signal])) {
            if (\is_callable($previous) && [$this, 'handle'] !== $previous) {
                $this->signalHandlers[$signal][] = $previous;
            }
        }

        $this->signalHandlers[$signal][] = $signalHandler;

        self::setHandler($signal, [$this, 'handle']);
    }

    /**
     * Tells whether signals are supported, or whether the given one is.
     *
     * On Windows, only SIGINT (2) is supported: it is received on Ctrl+C and Ctrl+Break.
     * As the SIG* constants are not defined there, isSupported() returns false when no signal is given.
     */
    public static function isSupported(?int $signal = null): bool
    {
        return \function_exists('pcntl_signal') || self::SIGINT === $signal && 'cli' === \PHP_SAPI && \function_exists('sapi_windows_set_ctrl_handler');
    }

    /**
     * @internal
     */
    public static function getHandler(int $signal): callable|int|string
    {
        if (\function_exists('pcntl_signal')) {
            return pcntl_signal_get_handler($signal);
        }

        return self::$windowsHandler ?? 0;
    }

    /**
     * @internal
     */
    public function handle(int $signal): void
    {
        // PHP cannot autoload a class that is already being autoloaded, so a handler that needs it would fail.
        // An alarm can be retried a second later; other signals cannot be delayed and run right away.
        if (\defined('SIGALRM') && \SIGALRM === $signal && self::isAutoloading()) {
            pcntl_alarm(1);

            return;
        }

        $count = \count($this->signalHandlers[$signal]);

        foreach ($this->signalHandlers[$signal] as $i => $signalHandler) {
            $hasNext = $i !== $count - 1;
            $signalHandler($signal, $hasNext);
        }
    }

    /**
     * Pushes the current active handlers onto the stack and clears the active list.
     *
     * This prepares the registry for a new set of handlers within a specific scope.
     *
     * @internal
     */
    public function pushCurrentHandlers(): void
    {
        // Restore the original OS-level disposition while the active map is empty,
        // so signals are not routed through handle() without a registered handler.
        foreach ($this->signalHandlers as $signal => $handlers) {
            if (isset($this->originalHandlers[$signal])) {
                self::setHandler($signal, $this->originalHandlers[$signal]);
            }
        }

        $this->stack[] = $this->signalHandlers;
        $this->signalHandlers = [];
    }

    /**
     * Restores the previous handlers from the stack, making them active.
     *
     * This also restores the original OS-level signal handler if no
     * more handlers are registered for a signal that was just popped.
     *
     * @internal
     */
    public function popPreviousHandlers(): void
    {
        $popped = $this->signalHandlers;
        $previous = array_pop($this->stack) ?? [];

        // Expose a transitional superset so handle() never reads a missing key
        // if a signal lands while the OS-level handlers below are being swapped.
        $this->signalHandlers = $previous + $popped;

        // Reinstall the registry handler for signals owned by the restored scope.
        foreach ($previous as $signal => $handlers) {
            self::setHandler($signal, [$this, 'handle']);
        }

        // Restore the original OS-level handler for signals no scope owns anymore.
        foreach ($popped as $signal => $handlers) {
            if (!isset($previous[$signal]) && isset($this->originalHandlers[$signal])) {
                // The default action of SIGALRM kills the process, so an alarm must not outlive the last handler.
                // The signal is ignored first so that an alarm raised meanwhile is neither fatal nor rescheduled.
                if ($this->alarmScheduled && \SIGALRM === $signal && \SIG_DFL === $this->originalHandlers[$signal] && !array_column($this->stack, \SIGALRM)) {
                    pcntl_signal(\SIGALRM, \SIG_IGN);
                    pcntl_alarm(0);
                    $this->alarmScheduled = false;
                }

                self::setHandler($signal, $this->originalHandlers[$signal]);
            }
        }

        $this->signalHandlers = $previous;
    }

    /**
     * @internal
     */
    public function scheduleAlarm(int $seconds): void
    {
        if (!\function_exists('pcntl_alarm')) {
            throw new RuntimeException('Alarms are not supported. Make sure that the "pcntl" extension is installed and that "pcntl_*" functions are not disabled by your php.ini\'s "disable_functions" directive.');
        }

        pcntl_alarm($seconds);
        $this->alarmScheduled = $seconds > 0;
    }

    private static function setHandler(int $signal, callable|int|string $handler): void
    {
        if (\function_exists('pcntl_signal')) {
            pcntl_signal($signal, $handler);
        } else {
            self::setWindowsHandler(\is_callable($handler) ? $handler : null);
        }
    }

    /**
     * Sets the handler called on Ctrl+C on Windows and returns the previous one; null restores the default behavior.
     *
     * @internal
     */
    public static function setWindowsHandler(?callable $handler): ?callable
    {
        $previous = self::$windowsHandler;
        self::$windowsHandler = $handler;

        // Windows calls a handler as many times as it was added, so add it once and remove it when it is not needed anymore:
        // Ctrl+C then ends the process again, even when PHP is blocked in a function call.
        if (self::$windowsHandler && !self::$windowsCtrlHandler) {
            $ctrlHandler = static function (): void {
                if (self::$windowsHandler) {
                    (self::$windowsHandler)(self::SIGINT);
                }
            };

            if (sapi_windows_set_ctrl_handler($ctrlHandler)) {
                self::$windowsCtrlHandler = $ctrlHandler;
            }
        } elseif (!self::$windowsHandler && self::$windowsCtrlHandler) {
            sapi_windows_set_ctrl_handler(self::$windowsCtrlHandler, false);
            self::$windowsCtrlHandler = null;
        }

        return $previous;
    }

    private static function isAutoloading(): bool
    {
        $autoloaders = ['spl_autoload_call' => [null]];

        foreach (spl_autoload_functions() as $autoloader) {
            if ($autoloader instanceof \Closure) {
                $r = new \ReflectionFunction($autoloader);
                $autoloader = [$r->getClosureThis() ?? $r->getClosureScopeClass()?->name, $r->name];
            } elseif (\is_object($autoloader)) {
                $autoloader = [$autoloader, '__invoke'];
            } elseif (\is_string($autoloader)) {
                $autoloader = [null, $autoloader];
            }

            $autoloaders[$autoloader[1]][] = $autoloader[0];
        }

        foreach (debug_backtrace(\DEBUG_BACKTRACE_PROVIDE_OBJECT | \DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (\in_array($frame['object'] ?? $frame['class'] ?? null, $autoloaders[$frame['function']] ?? [], true)) {
                return true;
            }
        }

        return false;
    }
}
