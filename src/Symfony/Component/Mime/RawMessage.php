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
            $source = $this->message;
            $this->message = fopen('php://temp', 'w+');
            if (stream_get_meta_data($source)['seekable'] && !rewind($source)) {
                throw new RuntimeException('Unable to rewind the raw message stream.');
            }
            // PHP can copy a whole stream without setting its EOF flag, only a read does it for sure
            if (false === stream_copy_to_stream($source, $this->message) || '' !== fread($source, 1) || !feof($source)) {
                throw new RuntimeException('Unable to copy the raw message stream.');
            }
        }
    }

    public function toString(): string
    {
        if (\is_string($this->message)) {
            return $this->message;
        }

        if (\is_resource($this->message)) {
            if (stream_get_meta_data($this->message)['seekable']) {
                rewind($this->message);
            }

            $message = '';
            while ('' !== $chunk = fread($this->message, 16372)) {
                if (false === $chunk) {
                    throw new RuntimeException('Unable to read the raw message stream.');
                }
                $message .= $chunk;
            }
            if (!feof($this->message)) {
                throw new RuntimeException('Unable to read the raw message stream.');
            }

            return $message;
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
            if (stream_get_meta_data($this->message)['seekable']) {
                rewind($this->message);
            }

            while ('' !== $chunk = fread($this->message, 16372)) {
                if (false === $chunk) {
                    throw new RuntimeException('Unable to read the raw message stream.');
                }

                yield $chunk;
            }
            if (!feof($this->message)) {
                throw new RuntimeException('Unable to read the raw message stream.');
            }

            return;
        }

        if ($this->message instanceof \Generator) {
            $message = fopen('php://temp', 'w+');
            foreach ($this->message as $chunk) {
                if (\strlen($chunk) !== @fwrite($message, $chunk)) {
                    throw new RuntimeException('Unable to buffer the raw message.');
                }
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
