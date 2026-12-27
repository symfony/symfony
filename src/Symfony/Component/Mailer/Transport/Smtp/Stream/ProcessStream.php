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

    public function setCommand(string $command): void
    {
        $this->command = $command;
    }

    public function setInteractive(bool $interactive): void
    {
        $this->interactive = $interactive;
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
    }

    public function terminate(): void
    {
        if (null !== $this->stream) {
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
}
