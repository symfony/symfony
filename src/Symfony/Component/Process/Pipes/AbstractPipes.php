<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Process\Pipes;

use Symfony\Component\Process\Exception\InvalidArgumentException;
use Symfony\Component\Process\Exception\RuntimeException;

/**
 * @author Romain Neutron <imprec@gmail.com>
 *
 * @internal
 */
abstract class AbstractPipes implements PipesInterface
{
    private const MAX_WRITE_SIZE = 65536;

    public array $pipes = [];

    private bool $writing = false;
    private mixed $currentInput = null;
    private string $inputBuffer = '';
    private int $inputOffset = 0;
    /** @var resource|\Iterator|null */
    private $input;
    private bool $blocked = true;
    private bool $hasInput;

    /**
     * @param resource|string|\Iterator|null $input
     */
    public function __construct($input)
    {
        $this->hasInput = null !== $input;

        if (\is_resource($input) || $input instanceof \Iterator) {
            $this->input = $input;
        } else {
            $this->inputBuffer = (string) $input;
        }
    }

    public function close(): void
    {
        foreach (array_keys($this->pipes) as $type) {
            $this->closePipe($type);
        }
    }

    /**
     * Returns the descriptors that make the process inherit the standard streams of the current process, except STDIN when an input is set.
     */
    protected function getInheritedStdioDescriptors(): array
    {
        // Fresh streams start at the current offset of each file descriptor. The STDIN/STDOUT/STDERR constants would make proc_open() seek back to the offset PHP last saw for them.
        return [
            $this->hasInput ? ['pipe', 'r'] : fopen('php://stdin', 'r'),
            fopen('php://stdout', 'w'),
            fopen('php://stderr', 'w'),
        ];
    }

    /**
     * Returns the descriptor of the standard input: a pipe when an input is set, the null device otherwise.
     */
    protected function getInputDescriptor(): array
    {
        // proc_open() opens /dev/null itself, outside of the open_basedir restriction
        return $this->hasInput ? ['pipe', 'r'] : ['null'];
    }

    /**
     * Unblocks streams.
     */
    protected function unblock(): void
    {
        if (!$this->blocked) {
            return;
        }

        foreach ($this->pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        if (\is_resource($this->input)) {
            stream_set_blocking($this->input, false);
        }

        $this->blocked = false;
    }

    /**
     * Writes input to stdin.
     *
     * @throws InvalidArgumentException When an input iterator yields a non supported value
     */
    protected function write(): ?array
    {
        // Checking the process status from a signal handler or input iterator can re-enter write().
        if (!isset($this->pipes[0]) || $this->writing) {
            return null;
        }

        $this->writing = true;
        try {
            return $this->writeInput();
        } finally {
            $this->writing = false;
        }
    }

    private function writeInput(): ?array
    {
        $input = $this->input;

        if ($input instanceof \Iterator) {
            if (!$input->valid()) {
                $input = null;
            } elseif (\is_resource($input = $this->currentInput ??= $input->current())) {
                stream_set_blocking($input, false);
            } elseif (!isset($this->inputBuffer[0])) {
                if (!\is_string($input)) {
                    if (!\is_scalar($input)) {
                        throw new InvalidArgumentException(\sprintf('"%s" yielded a value of type "%s", but only scalars and stream resources are supported.', get_debug_type($this->input), get_debug_type($input)));
                    }
                    $input = (string) $input;
                }
                $this->inputBuffer = $input;
                $this->currentInput = null;
                $this->input->next();
                $input = null;
            } else {
                $input = null;
            }
        }

        // An input callback can check the process status and close the pipes if the child exited.
        if (!isset($this->pipes[0])) {
            return null;
        }

        $w = [$this->pipes[0]];
        if ($input || isset($this->inputBuffer[0])) {
            $r = [];
            // If the check fails, we can still write to the non-blocking pipe unless a handler closed it.
            $this->select($r, $w, 0);

            if (!isset($this->pipes[0])) {
                return null;
            }
        }

        foreach ($w as $stdin) {
            if (isset($this->inputBuffer[0])) {
                do {
                    // a pipe accepts a few KB at a time, don't copy all the remaining input for each write; on Windows, one write takes it all
                    $data = substr($this->inputBuffer, $this->inputOffset, '\\' === \DIRECTORY_SEPARATOR ? null : self::MAX_WRITE_SIZE);

                    if (!isset($this->pipes[0]) || false === $written = @fwrite($stdin, $data)) {
                        $this->closeInputPipe();

                        return null;
                    }
                    $this->inputOffset += $written;

                    if (!isset($this->inputBuffer[$this->inputOffset])) {
                        $this->inputBuffer = '';
                        $this->inputOffset = 0;
                    }
                } while (isset($this->inputBuffer[0]) && $written === \strlen($data));

                if (isset($this->inputBuffer[0]) && isset($this->pipes[0])) {
                    return [$this->pipes[0]];
                }
            }

            if ($input) {
                while (true) {
                    // a stream that isn't readable at all, eg STDIN under nohup, doesn't reach its end: the process may not need its input
                    if (false === ($data = fread($input, self::CHUNK_SIZE)) && feof($input)) {
                        $this->closeInputPipe();

                        throw new RuntimeException('Failed to read the process input stream.');
                    }
                    if (!isset($data[0])) {
                        break;
                    }
                    if (!isset($this->pipes[0]) || false === $written = @fwrite($stdin, $data)) {
                        $this->closeInputPipe();

                        return null;
                    }
                    $data = substr($data, $written);
                    if (isset($data[0])) {
                        $this->inputBuffer = $data;

                        return isset($this->pipes[0]) ? [$this->pipes[0]] : null;
                    }
                }
                if (feof($input)) {
                    if ($this->input instanceof \Iterator) {
                        $this->currentInput = null;
                        $this->input->next();
                    } else {
                        $this->input = null;
                    }
                }
            }
        }

        // no input to read on resource, buffer is empty
        if (!isset($this->inputBuffer[0]) && !($this->input instanceof \Iterator ? $this->input->valid() : $this->input)) {
            $this->closeInputPipe();
        } elseif (!$w || $this->hasReadyInput()) {
            return isset($this->pipes[0]) ? [$this->pipes[0]] : null;
        }

        return null;
    }

    protected function closePipe(int $type): void
    {
        if (\is_resource($this->pipes[$type] ?? null)) {
            fclose($this->pipes[$type]);
        }
        unset($this->pipes[$type]);
    }

    protected function select(array &$read, ?array &$write, int $timeout): bool
    {
        $except = [];

        return false !== @stream_select($read, $write, $except, 0, $timeout);
    }

    /**
     * Tells whether the next chunk of input can be written without waiting.
     */
    private function hasReadyInput(): bool
    {
        if (!$this->input instanceof \Iterator || !$this->input->valid()) {
            return false;
        }

        $input = $this->currentInput ??= $this->input->current();

        return \is_scalar($input) && '' !== (string) $input;
    }

    private function closeInputPipe(): void
    {
        $this->closePipe(0);

        $this->currentInput = null;
        $this->input = null;
        $this->inputBuffer = '';
        $this->inputOffset = 0;
    }
}
