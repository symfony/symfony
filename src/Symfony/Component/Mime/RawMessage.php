<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime;

use Symfony\Component\Mime\Exception\LogicException;
use Symfony\Component\Mime\Exception\RuntimeException;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
class RawMessage
{
    private bool $isGeneratorClosed;

    /**
     * @param iterable<string>|string|resource $message
     */
    public function __construct(
        private $message,
    ) {
    }

    public function __destruct()
    {
        if (\is_resource($this->message)) {
            fclose($this->message);
        }
    }

    public function __clone()
    {
        if (\is_resource($this->message)) {
            $message = fopen('php://temp', 'w+');
            rewind($this->message);
            stream_copy_to_stream($this->message, $message);
            $this->message = $message;
        }
    }

    public function toString(): string
    {
        if (\is_string($this->message)) {
            return $this->message;
        }

        if (\is_resource($this->message)) {
            return stream_get_contents($this->message, -1, 0);
        }

        $message = '';
        foreach ($this->message as $chunk) {
            $message .= $chunk;
        }

        return $this->message = $message;
    }

    public function toIterable(): iterable
    {
        if ($this->isGeneratorClosed ?? false) {
            throw new LogicException('Unable to send the email as its generator is already closed.');
        }

        if (\is_string($this->message)) {
            yield $this->message;

            return;
        }

        if (\is_resource($this->message)) {
            rewind($this->message);
            while ('' !== $chunk = (string) fread($this->message, 8192)) {
                yield $chunk;
            }

            return;
        }

        if ($this->message instanceof \Generator) {
            $message = fopen('php://temp', 'w+');
            foreach ($this->message as $chunk) {
                fwrite($message, $chunk);
                yield $chunk;
            }
            $this->isGeneratorClosed = !$this->message->valid();
            $this->message = $message;

            return;
        }

        foreach ($this->message as $chunk) {
            yield $chunk;
        }
    }

    /**
     * Returns the size of the message in bytes, or null when it cannot be known without consuming the message.
     *
     * A message built from a generator is buffered to compute its size, and then read from that buffer.
     *
     * @throws RuntimeException if the message cannot be buffered
     */
    public function getSize(): ?int
    {
        if (\is_string($this->message)) {
            return \strlen($this->message);
        }

        if (\is_resource($this->message)) {
            if (!stream_get_meta_data($this->message)['seekable']) {
                return null;
            }

            return fstat($this->message)['size'] ?? null;
        }

        if (!$this->message instanceof \Generator) {
            return null;
        }

        $buffer = fopen('php://temp', 'w+');
        $size = 0;
        foreach ($this->message as $chunk) {
            $size += \strlen($chunk);
            if (\strlen($chunk) !== fwrite($buffer, $chunk)) {
                fclose($buffer);

                throw new RuntimeException('Unable to buffer the message to compute its size.');
            }
        }
        $this->message = $buffer;

        return $size;
    }

    /**
     * @throws LogicException if the message is not valid
     */
    public function ensureValidity(): void
    {
    }

    public function __serialize(): array
    {
        return [$this->toString()];
    }

    public function __unserialize(array $data): void
    {
        [$this->message] = $data;
    }
}
