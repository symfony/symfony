<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Transport;

use Symfony\Component\Clock\Clock;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\RuntimeException;
use Symfony\Component\Notifier\Exception\TransportExceptionInterface;
use Symfony\Component\Notifier\Exception\TransportGroupException;
use Symfony\Component\Notifier\Exception\UnregisteredRecipientException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

/**
 * Uses several Transports using a round robin algorithm.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class RoundRobinTransport implements TransportInterface
{
    /**
     * @var \SplObjectStorage<TransportInterface, float>
     */
    private \SplObjectStorage $deadTransports;

    /**
     * The transports that were already tried for the message being sent.
     *
     * @var \SplObjectStorage<TransportInterface, true>
     */
    private \SplObjectStorage $triedTransports;

    private array $transports = [];
    private int $retryPeriod;
    private int $cursor = -1;

    /**
     * @param TransportInterface[] $transports
     */
    public function __construct(array $transports, int $retryPeriod = 60)
    {
        if (!$transports) {
            throw new LogicException(\sprintf('"%s" must have at least one transport configured.', static::class));
        }

        $this->transports = array_values($transports);
        $this->deadTransports = new \SplObjectStorage();
        $this->triedTransports = new \SplObjectStorage();
        $this->retryPeriod = $retryPeriod;
    }

    public function __toString(): string
    {
        return implode(' '.$this->getNameSymbol().' ', \array_map('strval', $this->transports));
    }

    public function supports(MessageInterface $message): bool
    {
        foreach ($this->transports as $transport) {
            if ($transport->supports($message)) {
                return true;
            }
        }

        return false;
    }

    public function send(MessageInterface $message): SentMessage
    {
        if (!$this->supports($message)) {
            throw new LogicException(\sprintf('None of the configured Transports of "%s" supports the given message.', static::class));
        }

        $triedTransports = $this->triedTransports = new \SplObjectStorage();

        if (!$transport = $this->getNextTransport($message)) {
            foreach ($this->transports as $deadTransport) {
                if ($deadTransport->supports($message)) {
                    unset($this->deadTransports[$deadTransport]);
                }
            }
            $transport = $this->getNextTransport($message);
        }

        for (; $transport; $transport = $this->getNextTransport($message)) {
            $this->triedTransports[$transport] = true;

            try {
                return $transport->send($message);
            } catch (UnregisteredRecipientException $e) {
                // the transport works, only the recipient is gone
                throw $e;
            } catch (TransportExceptionInterface|HttpClientExceptionInterface|RuntimeException $e) {
                if (!$e instanceof TransportExceptionInterface && !$e instanceof HttpClientExceptionInterface && !$e->getPrevious() instanceof HttpClientExceptionInterface) {
                    throw $e;
                }

                $this->deadTransports[$transport] = $this->now();
                // A nested send can replace the set of transports tried for this message.
                $this->triedTransports = $triedTransports;
            }
        }

        throw new TransportGroupException('All transports failed.');
    }

    /**
     * Rotates the transport list around and returns the first instance.
     */
    protected function getNextTransport(MessageInterface $message): ?TransportInterface
    {
        if (-1 === $this->cursor) {
            $this->cursor = $this->getInitialCursor();
        }

        $cursor = $this->cursor;
        while (true) {
            $transport = $this->transports[$cursor];

            if ($transport->supports($message)) {
                if (!$this->isTransportDead($transport)) {
                    break;
                }

                if (!$this->triedTransports->offsetExists($transport) && ($this->now() - $this->deadTransports[$transport]) > $this->retryPeriod) {
                    unset($this->deadTransports[$transport]);

                    break;
                }
            }

            if ($this->cursor === $cursor = $this->moveCursor($cursor)) {
                return null;
            }
        }

        $this->cursor = $this->moveCursor($cursor);

        return $transport;
    }

    protected function isTransportDead(TransportInterface $transport): bool
    {
        return $this->deadTransports->offsetExists($transport) || $this->triedTransports->offsetExists($transport);
    }

    protected function getInitialCursor(): int
    {
        // the cursor initial value is randomized so that
        // when are not in a daemon, we are still rotating the transports
        return random_int(0, \count($this->transports) - 1);
    }

    protected function getNameSymbol(): string
    {
        return '&&';
    }

    private function moveCursor(int $cursor): int
    {
        return ++$cursor >= \count($this->transports) ? 0 : $cursor;
    }

    private function now(): float
    {
        if (!class_exists(Clock::class)) {
            return microtime(true);
        }

        $now = Clock::get()->now();

        return \PHP_INT_SIZE >= 8 ? $now->getTimestamp() + $now->getMicrosecond() / 1e6 : (float) $now->format('U.u');
    }
}

// @php-cs-fixer-ignore random_api_migration
