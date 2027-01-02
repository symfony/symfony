<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Handler;

use Symfony\Component\Messenger\Exception\LogicException;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 */
class Acknowledger
{
    private ?\Closure $ack;
    private \Throwable|false|null $error = null;
    private mixed $result = null;
    private bool $released = false;

    /**
     * @param \Closure(\Throwable|null, mixed):void|null $ack
     */
    public function __construct(
        private string $handlerClass,
        ?\Closure $ack = null,
    ) {
        $this->ack = $ack ?? static function () {};
    }

    /**
     * @param mixed $result
     */
    public function ack($result = null): void
    {
        $this->doAck(null, $result);
    }

    public function nack(\Throwable $error): void
    {
        $this->doAck($error);
    }

    /**
     * Allows the handler to not call this acknowledger, because it threw an exception that gives the message its outcome.
     *
     * @internal
     */
    public function release(): void
    {
        $this->released = true;
    }

    public function getError(): ?\Throwable
    {
        return $this->error ?: null;
    }

    public function getResult(): mixed
    {
        return $this->result;
    }

    public function isAcknowledged(): bool
    {
        return null === $this->ack;
    }

    public function __destruct()
    {
        if (null !== $this->ack && !$this->released) {
            throw new LogicException(\sprintf('The acknowledger was not called by the "%s" batch handler.', $this->handlerClass));
        }
    }

    private function doAck(?\Throwable $e = null, mixed $result = null): void
    {
        if (!($ack = $this->ack) || (null !== $this->error && (false !== $this->error || null === $e))) {
            throw new LogicException(\sprintf('The acknowledger cannot be called twice by the "%s" batch handler.', $this->handlerClass));
        }
        $this->error = $e ?: false;
        $this->result = $result;
        $ack($e, $result);
        $this->ack = null;
    }
}
