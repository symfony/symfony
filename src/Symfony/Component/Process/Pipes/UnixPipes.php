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

use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedPollOperationException;
use Io\Poll\PollException;
use Io\Poll\Watcher;
use Symfony\Component\Process\Process;
use Time\Duration;

/**
 * UnixPipes implementation uses unix pipes as handles.
 *
 * @author Romain Neutron <imprec@gmail.com>
 *
 * @internal
 */
class UnixPipes extends AbstractPipes
{
    /**
     * Stops reading a pipe once this many bytes were read, so that one piece of output stays bounded.
     */
    private const MAX_READ_SIZE = 1048576;

    private Context|false|null $poll = null;

    /** @var array<int, Watcher> */
    private array $watchers = [];

    public function __construct(
        private ?bool $ttyMode,
        private bool $ptyMode,
        mixed $input,
        private bool $haveReadSupport,
        private bool $stdioInherited = false,
    ) {
        parent::__construct($input);
    }

    public function __serialize(): array
    {
        throw new \BadMethodCallException('Cannot serialize '.__CLASS__);
    }

    public function __unserialize(array $data): void
    {
        throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
    }

    public function __destruct()
    {
        $this->close();
    }

    public function close(): void
    {
        parent::close();
        $this->poll = null;
    }

    public function getDescriptors(): array
    {
        if ($this->stdioInherited) {
            return $this->getInheritedStdioDescriptors();
        }

        if (!$this->haveReadSupport) {
            return [
                $this->getInputDescriptor(),
                ['null'],
                ['null'],
            ];
        }

        if ($this->ttyMode) {
            return [
                ['file', '/dev/tty', 'r'],
                ['file', '/dev/tty', 'w'],
                ['file', '/dev/tty', 'w'],
            ];
        }

        if ($this->ptyMode && Process::isPtySupported()) {
            return [
                ['pty'],
                ['pty'],
                ['pipe', 'w'], // stderr needs to be in a pipe to correctly split error and output, since PHP will use the same stream for both
            ];
        }

        return [
            $this->getInputDescriptor(),
            ['pipe', 'w'], // stdout
            ['pipe', 'w'], // stderr
        ];
    }

    public function getFiles(): array
    {
        return [];
    }

    public function readAndWrite(bool $blocking, bool $close = false): array
    {
        $this->unblock();
        $w = $this->write();

        $read = [];
        $r = $this->pipes;
        unset($r[0]);

        if ($r || $w) {
            // let's have a look if something changed in streams
            set_error_handler($this->handleError(...));
            try {
                $selected = $this->select($r, $w, $blocking ? (int) (Process::TIMEOUT_PRECISION * 1E6) : 0);
            } finally {
                restore_error_handler();
            }

            if (!$selected) {
                // if a system call has been interrupted, forget about it, let's try again
                // otherwise, an error occurred, let's reset pipes
                if (!$this->hasSystemCallBeenInterrupted()) {
                    $this->close();
                }

                return $read;
            }
        }

        foreach ($r as $pipe) {
            // prior PHP 5.4 the array passed to stream_select is modified and
            // lose key association, we have to find back the key
            $read[$type = array_search($pipe, $this->pipes, true)] = '';

            do {
                $data = @fread($pipe, self::CHUNK_SIZE);
                $read[$type] .= $data;
            } while (isset($data[0]) && ($close || isset($data[self::CHUNK_SIZE - 1])) && !isset($read[$type][self::MAX_READ_SIZE - 1]));

            if (!isset($read[$type][0])) {
                unset($read[$type]);
            }

            if ($close && feof($pipe)) {
                $this->closePipe($type);
            }
        }

        return $read;
    }

    public function haveReadSupport(): bool
    {
        return $this->haveReadSupport;
    }

    public function areOpen(): bool
    {
        return (bool) $this->pipes;
    }

    protected function closePipe(int $type): void
    {
        $this->unwatch($type);

        parent::closePipe($type);
    }

    protected function select(array &$read, ?array &$write, int $timeout): bool
    {
        if (false === $this->poll || \PHP_VERSION_ID < 80600 || !class_exists(Context::class, false)) {
            return parent::select($read, $write, $timeout);
        }

        $readable = [];
        try {
            $poll = $this->poll ??= new Context();
            foreach ($read as $type => $pipe) {
                $this->watchers[$type] ??= $poll->add(new \StreamPollHandle($pipe), [Event::Read], $type);

                // The stream can have buffered data even when its descriptor is not ready.
                if (stream_get_meta_data($pipe)['unread_bytes']) {
                    $readable[$type] = $pipe;
                }
            }

            if ($write) {
                $this->watchers[0] ??= $poll->add(new \StreamPollHandle($write[0]), [Event::Write], 0);
            } else {
                $this->unwatch(0);
            }

            $ready = $poll->wait(Duration::fromMicroseconds($readable ? 0 : $timeout));
        } catch (PollException $e) {
            if (FailedPollOperationException::ERROR_INTERRUPTED !== $e->getCode()) {
                $this->watchers = [];
                $this->poll = false;

                return parent::select($read, $write, $timeout);
            }

            $ready = [];
        }

        $writable = [];
        foreach ($ready as $watcher) {
            $type = $watcher->getData();
            if (0 === $type) {
                $writable = $write;
            } elseif (isset($read[$type])) {
                $readable[$type] = $read[$type];
            }
        }

        $read = $readable;
        $write = $writable;

        return true;
    }

    private function unwatch(int $type): void
    {
        if (isset($this->watchers[$type])) {
            $this->watchers[$type]->remove();
            unset($this->watchers[$type]);
        }
    }
}
