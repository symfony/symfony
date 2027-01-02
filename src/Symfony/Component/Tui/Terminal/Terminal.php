<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Terminal;

use Revolt\EventLoop;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Tui\Input\StdinBuffer;

/**
 * Real terminal implementation using stdin/stdout.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class Terminal implements TerminalInterface
{
    use TerminalEscapeTrait {
        setTitle as private writeTitle;
    }

    // How long an incomplete escape sequence waits for the rest of its bytes, in seconds
    private const float PENDING_INPUT_TIMEOUT = 0.05;
    // How long the start of a sequence that is no key waits for its end after that, before it is dropped, in seconds
    private const float SPLIT_SEQUENCE_TIMEOUT = 1.0;
    // How long a lone ESC waits for the rest of an escape sequence, locally and over SSH, in seconds
    private const float ESCAPE_TIMEOUT = 0.01;
    private const float SSH_ESCAPE_TIMEOUT = 0.1;
    // How long stop() waits for the reply that ends the input still on its way, in seconds
    private const int DISCARD_INPUT_TIMEOUT = 1;
    // How often the timer that keeps the event loop alive without STDIN fires, in seconds: the loop sleeps until then with usleep(), which takes at most about 71 minutes on PHP 8.6
    private const float KEEP_ALIVE_INTERVAL = 60.0;

    private static ?ColorMode $colorMode = null;

    private ?StdinBuffer $stdinBuffer = null;

    private string $initialSttyState = '';
    private bool $kittyProtocolActive = false;
    private bool $started = false;
    private ?string $title = null;
    private bool $titleSaved = false;
    private ?string $stdinCallbackId = null;
    private ?string $signalCallbackId = null;
    private ?string $pendingInputTimerId = null;
    private ?string $keepAliveTimerId = null;

    /** @var (\Closure(string): void)|null */
    private ?\Closure $onInput = null;

    /** @var (\Closure(): void)|null */
    private ?\Closure $onResize = null;

    /** @var (\Closure(): void)|null */
    private ?\Closure $onKittyProtocolActivated = null;

    // Cached terminal dimensions (refreshed on SIGWINCH)
    private ?int $cachedColumns = null;
    private ?int $cachedRows = null;

    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher = new EventDispatcher(),
    ) {
    }

    /**
     * Get the colors the terminal supports, detected from the COLORTERM and TERM environment variables unless setColorMode() was called.
     */
    public static function getColorMode(): ColorMode
    {
        return self::$colorMode ??= ColorMode::fromEnvironment();
    }

    /**
     * Force the colors written to the terminal, like when COLORTERM is lost over SSH.
     *
     * Colors that the mode does not have are replaced by similar ones it has.
     *
     * @param ColorMode|null $colorMode null to detect it again
     */
    public static function setColorMode(?ColorMode $colorMode): void
    {
        self::$colorMode = $colorMode;
    }

    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    public function start(callable $onInput, callable $onResize, callable $onKittyProtocolActivated): void
    {
        if ($this->started) {
            return;
        }

        $this->onInput = $onInput(...);
        $this->onResize = $onResize(...);
        $this->onKittyProtocolActivated = $onKittyProtocolActivated(...);
        $this->started = true;

        // SIGWINCH was not watched until now, so the size may have changed since it was read
        $this->cachedColumns = null;
        $this->cachedRows = null;

        // Save initial terminal state and enable raw mode
        if ($this->hasSttyAvailable()) {
            $this->initialSttyState = (string) shell_exec('stty -g');

            // Enable raw mode, equivalent to cfmakeraw(), matching Node.js
            // setRawMode(true) used by the Pi reference implementation.
            // This disables canonical mode, echo, signal interpretation, and
            // extended input processing so that ALL key combinations (including
            // Ctrl+C, Ctrl+Z, Alt+Backspace) are delivered as raw bytes to the
            // application rather than being intercepted by the kernel.
            shell_exec('stty raw -echo');
        }

        // Set up stdin buffer for proper sequence parsing - must be done
        // BEFORE sending any queries so responses can be captured
        $this->setupStdinBuffer();

        // Enable bracketed paste mode
        $this->write("\x1b[?2004h");

        // stop() gave the terminal its own title back
        if (null !== $this->title && !$this->titleSaved) {
            $this->setTitle($this->title);
        }

        // Set up signal handlers for resize using Revolt's event loop
        if (\defined('SIGWINCH')) {
            $this->signalCallbackId = EventLoop::onSignal(\SIGWINCH, function (): void {
                // Clear cached dimensions so they get re-read
                $this->cachedColumns = null;
                $this->cachedRows = null;

                if (null !== $this->onResize) {
                    ($this->onResize)();
                }
            });
        }

        // Query for Kitty keyboard protocol support
        // If terminal supports it, it will respond with \x1b[?<flags>u
        // which is handled in setupStdinBuffer()
        $this->write("\x1b[?u");

        // Register STDIN watcher with Revolt's event loop for non-blocking input
        $this->stdinCallbackId = EventLoop::onReadable(\STDIN, function (): void {
            $data = fread(\STDIN, 4096);
            if (false !== $data && '' !== $data) {
                $this->processInput($data);
            } elseif (false === $data || stream_get_meta_data(\STDIN)['eof']) {
                // A stream at EOF stays readable, so watching it would run this callback on every turn of the loop.
                // An empty read without EOF only means that no data is ready yet.
                $this->stopReadingStdin();

                // Keep the event loop alive. Without pcntl, nothing else may be left to wait for and the loop would end.
                // With pcntl, a loop that only waits for a signal can fail on PHP 8.6, as usleep() rejects an endless sleep there.
                $this->keepAliveTimerId = EventLoop::repeat(self::KEEP_ALIVE_INTERVAL, static function (): void {});
            }
        });
    }

    public function stop(): void
    {
        if (!$this->started) {
            return;
        }
        $this->started = false;

        // Cancel STDIN watcher and the timer that kept the loop alive without it
        $this->stopReadingStdin();

        if (null !== $this->keepAliveTimerId) {
            EventLoop::cancel($this->keepAliveTimerId);
            $this->keepAliveTimerId = null;
        }

        if (null !== $this->pendingInputTimerId) {
            EventLoop::cancel($this->pendingInputTimerId);
            $this->pendingInputTimerId = null;
        }

        // Cancel signal watcher
        if (null !== $this->signalCallbackId) {
            EventLoop::cancel($this->signalCallbackId);
            $this->signalCallbackId = null;
        }

        // Disable bracketed paste mode
        $this->write("\x1b[?2004l");

        // Restore the title saved by setTitle() (XTWINOPS)
        if ($this->titleSaved) {
            $this->write("\x1b[23;0t");
            $this->titleSaved = false;
        }

        // Disable Kitty keyboard protocol if we enabled it
        if ($this->kittyProtocolActive) {
            $this->write("\x1b[<u");
            $this->kittyProtocolActive = false;
            $this->discardPendingInput();
        }

        // Clear stdin buffer
        if (null !== $this->stdinBuffer) {
            $this->stdinBuffer->clear();
            $this->stdinBuffer = null;
        }

        // Restore terminal state
        if ('' !== $this->initialSttyState) {
            shell_exec('stty '.escapeshellarg(trim($this->initialSttyState)));
        }

        $this->onInput = null;
        $this->onResize = null;
        $this->onKittyProtocolActivated = null;
    }

    public function write(string $data): void
    {
        $data = self::getColorMode()->reduce($data);

        // STDOUT is non-blocking when the event loop driver made STDIN non-blocking, as they usually share the same file description.
        // The write is finished synchronously, so that a frame is never partially drawn.
        while ('' !== $data) {
            if (false === $written = @fwrite(\STDOUT, $data)) {
                return;
            }

            $data = substr($data, $written);

            if ('' !== $data) {
                $read = $except = null;
                $write = [\STDOUT];
                @stream_select($read, $write, $except, null);
            }
        }

        fflush(\STDOUT);
    }

    public function setTitle(string $title): void
    {
        // Save the title of the terminal, for stop() to restore it (XTWINOPS)
        if (!$this->titleSaved) {
            $this->write("\x1b[22;0t");
            $this->titleSaved = true;
        }

        $this->title = $title;
        $this->writeTitle($title);
    }

    public function getColumns(): int
    {
        if (null === $this->cachedColumns) {
            $this->refreshDimensions();
        }

        return $this->cachedColumns ?: self::getSizeFromEnv('COLUMNS') ?? 80;
    }

    public function getRows(): int
    {
        if (null === $this->cachedRows) {
            $this->refreshDimensions();
        }

        return $this->cachedRows ?: self::getSizeFromEnv('LINES') ?? 24;
    }

    public function isKittyProtocolActive(): bool
    {
        return $this->kittyProtocolActive;
    }

    public function bell(): void
    {
        if ('Darwin' === \PHP_OS_FAMILY && file_exists('/System/Library/Sounds/Glass.aiff')) {
            // On macOS, play the system sound in the background to avoid
            // blocking the event loop.
            $this->fireAndForget(['afplay', '/System/Library/Sounds/Glass.aiff']);

            return;
        }

        $this->write("\x07");
    }

    public function isVirtual(): bool
    {
        return false;
    }

    /**
     * Start a command in the background (fire-and-forget).
     *
     * The command is backgrounded via the shell so that proc_close()
     * returns immediately without waiting for it to finish, and without
     * leaking process resources or accumulating zombies.
     *
     * @param list<string> $command
     */
    private function fireAndForget(array $command): void
    {
        $cmd = implode(' ', array_map('escapeshellarg', $command)).' >/dev/null 2>&1 &';
        $process = proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        if (\is_resource($process)) {
            fclose($pipes[0]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    /**
     * Refresh terminal dimensions from stty.
     */
    private function refreshDimensions(): void
    {
        // Query terminal size directly using stty
        // shell_exec is required here because stty must operate on the
        // process's own tty; proc_open gives the child a pipe, not the tty.
        $sttyOutput = $this->hasSttyAvailable() ? shell_exec('stty size 2>/dev/null') : null;

        if (null !== $sttyOutput && false !== $sttyOutput && preg_match('/^(\d+)\s+(\d+)$/', trim($sttyOutput), $matches)) {
            $this->cachedRows = (int) $matches[1];
            $this->cachedColumns = (int) $matches[2];
        } else {
            // Unknown without a terminal on stdin, like the "0 0" of a pseudo-terminal whose size was never set
            $this->cachedColumns = 0;
            $this->cachedRows = 0;
        }
    }

    /**
     * Set up StdinBuffer to split batched input into individual sequences.
     */
    private function setupStdinBuffer(): void
    {
        $this->stdinBuffer = new StdinBuffer($this->eventDispatcher);

        // Kitty protocol response pattern: \x1b[?<flags>u
        $kittyResponsePattern = '/^\x1b\[\?(\d+)u$/';

        // Forward individual sequences to the input handler
        $this->stdinBuffer->onData(function (string $sequence) use ($kittyResponsePattern): void {
            // Check for Kitty protocol response (only if not already enabled)
            if (!$this->kittyProtocolActive && preg_match($kittyResponsePattern, $sequence)) {
                $this->kittyProtocolActive = true;
                // Enable Kitty keyboard protocol with enhanced features
                // Flag 1 = disambiguate escape codes
                // Flag 2 = report event types (press/repeat/release)
                // Flag 4 = report alternate keys
                $this->write("\x1b[>7u");

                // Notify the TUI that Kitty protocol is active
                if (null !== $this->onKittyProtocolActivated) {
                    ($this->onKittyProtocolActivated)();
                }

                return; // Don't forward protocol response to TUI
            }

            if (null !== $this->onInput) {
                ($this->onInput)($sequence);
            }
        });

        // Re-wrap paste content with bracketed paste markers
        $this->stdinBuffer->onPaste(function (string $content): void {
            if (null !== $this->onInput) {
                ($this->onInput)("\x1b[200~".$content."\x1b[201~");
            }
        });
    }

    /**
     * Check if stty is available on this system.
     */
    private function hasSttyAvailable(): bool
    {
        static $available = null;

        if (null !== $available) {
            return $available;
        }

        if ('\\' === \DIRECTORY_SEPARATOR) {
            return $available = false;
        }

        return $available = (bool) shell_exec('stty 2>/dev/null');
    }

    /**
     * Discard the input sent before the terminal stopped using the Kitty protocol.
     *
     * Over a slow connection, the release of the key that quits is still on its way, and the shell would read it as text.
     * The terminal replies to the query after everything it sent before, so the reply tells when to stop reading.
     */
    private function discardPendingInput(): void
    {
        $this->write("\x1b[?u");

        // Read byte by byte and unbuffered, as what follows the reply is for the shell
        stream_set_read_buffer(\STDIN, 0);
        $input = '';
        $deadline = hrtime(true) + self::DISCARD_INPUT_TIMEOUT * 1_000_000_000;

        while (!preg_match('/\x1b\[\?\d+u$/D', $input) && 0 < $timeout = intdiv($deadline - hrtime(true), 1000)) {
            $read = [\STDIN];
            $write = $except = null;
            // Interrupted by a signal when false
            if (!@stream_select($read, $write, $except, 0, $timeout)) {
                continue;
            }

            $data = fread(\STDIN, 1);
            if (false === $data || ('' === $data && feof(\STDIN))) {
                return;
            }

            // The reply is much shorter than that
            $input = substr($input, -16).$data;
        }
    }

    private function stopReadingStdin(): void
    {
        if (null !== $this->stdinCallbackId) {
            EventLoop::cancel($this->stdinCallbackId);
            $this->stdinCallbackId = null;
        }
    }

    private function processInput(string $data): void
    {
        if (null !== $this->pendingInputTimerId) {
            EventLoop::cancel($this->pendingInputTimerId);
            $this->pendingInputTimerId = null;
        }

        if (null === $stdinBuffer = $this->stdinBuffer) {
            return;
        }

        $stdinBuffer->process($data);

        // An InputEvent listener may call stop() during process()
        if (!$this->started) {
            return;
        }

        // Give up on a pending escape sequence when the rest of it does not arrive in time, so that input is not held back behind a sequence that never completes.
        // A lone ESC is the Escape key unless the rest of a sequence follows: a read can end right after it, over SSH in particular, so it waits too.
        $pending = $stdinBuffer->getBuffer();
        if ('' !== $pending) {
            $timeout = "\x1b" === $pending ? $this->getEscapeTimeout() : self::PENDING_INPUT_TIMEOUT;
            $this->pendingInputTimerId = EventLoop::delay($timeout, function (): void {
                $this->pendingInputTimerId = null;
                $this->stdinBuffer?->flushPending();

                // An InputEvent listener may call stop()
                if ($this->started && '' !== $this->stdinBuffer?->getBuffer()) {
                    $this->pendingInputTimerId = EventLoop::delay(self::SPLIT_SEQUENCE_TIMEOUT, function (): void {
                        $this->pendingInputTimerId = null;
                        $this->stdinBuffer?->dropPending();
                    });
                }
            });
        }
    }

    /**
     * How long a lone ESC waits for the rest of an escape sequence before it is the Escape key, in seconds.
     *
     * Legacy Alt+key input is ESC followed by the key, so a high-latency connection needs a longer window to reassemble it.
     */
    private function getEscapeTimeout(): float
    {
        return false !== getenv('SSH_CONNECTION') || false !== getenv('SSH_TTY') ? self::SSH_ESCAPE_TIMEOUT : self::ESCAPE_TIMEOUT;
    }

    private static function getSizeFromEnv(string $name): ?int
    {
        $size = getenv($name);

        return false !== $size && ctype_digit($size) && 0 < (int) $size ? (int) $size : null;
    }
}
