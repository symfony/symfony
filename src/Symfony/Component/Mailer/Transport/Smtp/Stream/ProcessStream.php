<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Transport\Smtp\Stream;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * A stream supporting local processes.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Chris Corbyn
 *
 * @internal
 */
final class ProcessStream extends AbstractStream
{
    private string $command;
    private bool $interactive = false;
    private ?float $timeout = null;
    private bool $timedOut = false;
    private ?float $deadline = null;
    private bool $errIsTempFile = false;

    public function setCommand(string $command): void
    {
        $this->command = $command;
    }

    public function setInteractive(bool $interactive): void
    {
        $this->interactive = $interactive;
    }

    public function setTimeout(?float $timeout): static
    {
        $this->timeout = $timeout;

        if (null !== $this->stream && null !== $timeout && '\\' !== \DIRECTORY_SEPARATOR) {
            $this->setNonBlocking();
        }

        return $this;
    }

    public function getTimeout(): ?float
    {
        return $this->timeout;
    }

    public function write(string $bytes, bool $debug = true): void
    {
        if (null === $this->timeout) {
            parent::write($bytes, $debug);

            return;
        }

        if ($this->timedOut) {
            throw $this->createTimeoutException();
        }

        if ('\\' === \DIRECTORY_SEPARATOR) {
            parent::write($bytes, $debug);

            return;
        }

        if ($debug) {
            $this->recordDebugWrite($bytes);
        }

        $bytesToWrite = \strlen($bytes);
        $totalBytesWritten = 0;
        $deadline = $this->deadline ?? (microtime(true) + $this->timeout);
        $waited = false;

        while ($totalBytesWritten < $bytesToWrite) {
            $bytesWritten = @fwrite($this->in, substr($bytes, $totalBytesWritten));
            if (false === $bytesWritten) {
                throw new TransportException('Unable to write bytes on the wire.');
            }
            if (0 < $bytesWritten) {
                $totalBytesWritten += $bytesWritten;
                $waited = false;
                if (null === $this->deadline) {
                    $deadline = microtime(true) + $this->timeout;
                }

                continue;
            }
            if ($waited) {
                throw new TransportException('Unable to write bytes on the wire.');
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $this->timedOut = true;

                throw $this->createTimeoutException();
            }

            $ready = $this->waitForStream($this->in, true, $remaining);
            if (0 === $ready) {
                $this->timedOut = true;

                throw $this->createTimeoutException();
            }
            if (false === $ready) {
                throw new TransportException('Unable to write bytes on the wire.');
            }
            if (null !== $ready) {
                $waited = true;
            }
        }
    }

    public function readLine(): string
    {
        if (null === $this->timeout) {
            return parent::readLine();
        }

        if ($this->timedOut) {
            throw $this->createTimeoutException();
        }

        if ('\\' === \DIRECTORY_SEPARATOR) {
            return parent::readLine();
        }

        if (feof($this->out)) {
            return '';
        }

        $deadline = $this->deadline ?? (microtime(true) + $this->timeout);
        $line = '';

        while (true) {
            $chunk = @fgets($this->out);
            if (false !== $chunk && '' !== $chunk) {
                $line .= $chunk;
                if (str_ends_with($line, "\n")) {
                    $this->recordDebugRead($line);

                    return $line;
                }

                continue;
            }

            if (feof($this->out)) {
                if ('' !== $line) {
                    $this->recordDebugRead($line);

                    return $line;
                }

                throw new TransportException(\sprintf('Connection to "%s" has been closed unexpectedly.', $this->getReadConnectionDescription()));
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $this->timedOut = true;

                throw $this->createTimeoutException();
            }

            $ready = $this->waitForStream($this->out, false, $remaining);
            if (0 === $ready) {
                $this->timedOut = true;

                throw $this->createTimeoutException();
            }
            if (false === $ready) {
                throw new TransportException(\sprintf('Unable to read from connection to "%s": ', $this->getReadConnectionDescription()).(error_get_last()['message'] ?? ''));
            }
        }
    }

    public function initialize(): void
    {
        if (!\function_exists('proc_open')) {
            throw new TransportException('Unable to start the process: the "proc_open()" function is not available on your PHP installation.');
        }

        // A full stderr pipe can block the process while we are reading stdout or writing stdin: use a file when possible
        $err = @tmpfile();

        $descriptorSpec = [
            0 => ['pipe', 'r'],
            // Only interactive sendmail needs a pipe for SMTP replies.
            1 => !$this->interactive && $err ? $err : ['pipe', 'w'],
            2 => $err ?: ['pipe', '\\' === \DIRECTORY_SEPARATOR ? 'a' : 'w'],
        ];
        $pipes = [];
        if (false === $stream = proc_open($this->command, $descriptorSpec, $pipes)) {
            throw new TransportException('Process could not be started.');
        }
        $this->stream = $stream;
        $this->in = &$pipes[0];
        $this->out = $pipes[1] ?? null;
        $this->err = $err ?: $pipes[2];
        $this->timedOut = false;
        $this->errIsTempFile = false !== $err;
        $this->deadline = !$this->interactive && null !== $this->timeout ? microtime(true) + $this->timeout : null;

        if (null !== $this->timeout && '\\' !== \DIRECTORY_SEPARATOR) {
            $this->setNonBlocking();
        }
    }

    public function terminate(): void
    {
        if (null === $this->stream) {
            $this->timedOut = false;
            $this->deadline = null;
            $this->errIsTempFile = false;
            parent::terminate();

            return;
        }

        if (null === $this->timeout && !$this->timedOut) {
            fclose($this->in);
            $out = '';
            if (null !== $this->out) {
                $out = stream_get_contents($this->out);
                fclose($this->out);
            }
            $err = stream_get_contents($this->err);
            $exitCode = proc_close($this->stream);
            if (\is_resource($this->err)) {
                // proc_close() closes the pipes: this is the temporary file, and the process is done writing to it
                rewind($this->err);
                $err = stream_get_contents($this->err);
                fclose($this->err);
            }
            if (0 !== $exitCode && !$this->interactive) {
                $errorMessage = 'Process failed with exit code '.$exitCode.': '.$out.$err;
            }

            parent::terminate();

            if (isset($errorMessage)) {
                throw new TransportException($errorMessage);
            }

            return;
        }

        $timedOut = $this->timedOut;
        $deadline = $this->deadline ?? (microtime(true) + $this->timeout);
        $errIsTempFile = $this->errIsTempFile;
        $this->timedOut = false;
        $this->deadline = null;
        $this->errIsTempFile = false;

        if ($timedOut) {
            if (\is_resource($this->in)) {
                fclose($this->in);
            }
            if (\is_resource($this->out)) {
                fclose($this->out);
            }
            if (\is_resource($this->err)) {
                fclose($this->err);
            }
            $this->forceTerminate($this->stream);
            parent::terminate();

            return;
        }

        if (\is_resource($this->in)) {
            fclose($this->in);
        }

        $out = '';
        $err = '';
        $status = null;

        while (true) {
            if ('\\' !== \DIRECTORY_SEPARATOR) {
                if (\is_resource($this->out)) {
                    $out .= $this->drainPipe($this->out);
                }
                if (!$errIsTempFile && \is_resource($this->err)) {
                    $err .= $this->drainPipe($this->err);
                }
            }

            $status = proc_get_status($this->stream);
            if (!$status['running']) {
                break;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                if (\is_resource($this->out)) {
                    fclose($this->out);
                }
                if (\is_resource($this->err)) {
                    fclose($this->err);
                }
                $this->forceTerminate($this->stream);
                parent::terminate();

                throw $this->createTimeoutException();
            }

            $wait = min($remaining, 0.01);
            $read = [];
            if ('\\' !== \DIRECTORY_SEPARATOR) {
                if (\is_resource($this->out) && !feof($this->out)) {
                    $read[] = $this->out;
                }
                if (!$errIsTempFile && \is_resource($this->err) && !feof($this->err)) {
                    $read[] = $this->err;
                }
            }
            if ([] !== $read) {
                $write = $except = [];
                $sec = (int) $wait;
                $usec = (int) (($wait - $sec) * 1000000);
                @stream_select($read, $write, $except, $sec, $usec);
            } else {
                usleep((int) ($wait * 1000000));
            }
        }

        if (\is_resource($this->out)) {
            $out .= $this->drainPipe($this->out);
            fclose($this->out);
        }
        if (!$errIsTempFile && \is_resource($this->err)) {
            $err .= $this->drainPipe($this->err);
            fclose($this->err);
        }

        $closeCode = proc_close($this->stream);
        $exitCode = 0 <= ($status['exitcode'] ?? -1) ? $status['exitcode'] : $closeCode;

        if ($errIsTempFile && \is_resource($this->err)) {
            rewind($this->err);
            $err = stream_get_contents($this->err);
            fclose($this->err);
        }

        if (0 !== $exitCode && !$this->interactive) {
            $errorMessage = 'Process failed with exit code '.$exitCode.': '.$out.$err;
        }

        parent::terminate();

        if (isset($errorMessage)) {
            throw new TransportException($errorMessage);
        }
    }

    protected function getReadConnectionDescription(): string
    {
        return 'process '.$this->command;
    }

    private function setNonBlocking(): void
    {
        if (\is_resource($this->in)) {
            stream_set_blocking($this->in, false);
        }
        if (\is_resource($this->out)) {
            stream_set_blocking($this->out, false);
        }
        if (!$this->errIsTempFile && \is_resource($this->err)) {
            stream_set_blocking($this->err, false);
        }
    }

    private function createTimeoutException(): TransportException
    {
        return new TransportException(\sprintf('Connection to "%s" timed out.', $this->getReadConnectionDescription()));
    }

    private function waitForStream($stream, bool $forWrite, float $timeout): int|false|null
    {
        $read = $forWrite ? [] : [$stream];
        $write = $forWrite ? [$stream] : [];
        $except = [];
        $sec = (int) $timeout;
        $usec = (int) (($timeout - $sec) * 1000000);
        $interrupted = false;

        $previous = set_error_handler(static function (int $type, string $msg) use (&$interrupted, &$previous) {
            if (\E_WARNING === $type && str_contains($msg, 'Interrupted system call')) {
                $interrupted = true;

                return true;
            }

            return $previous ? $previous($type, $msg) : false;
        });

        try {
            $ready = @stream_select($read, $write, $except, $sec, $usec);
        } finally {
            restore_error_handler();
        }

        if ($interrupted) {
            return null;
        }

        return $ready;
    }

    private function drainPipe($pipe): string
    {
        $data = '';
        while (false !== $chunk = @fread($pipe, 8192)) {
            if ('' === $chunk) {
                break;
            }
            $data .= $chunk;
        }

        return $data;
    }

    private function forceTerminate($process): void
    {
        @proc_terminate($process);

        $graceDeadline = microtime(true) + 0.1;
        while (proc_get_status($process)['running'] && microtime(true) < $graceDeadline) {
            usleep(5000);
        }

        if (proc_get_status($process)['running']) {
            @proc_terminate($process, 9);
        }

        @proc_close($process);
    }
}
