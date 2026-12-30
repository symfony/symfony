<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Transport;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnconfirmedDeliveryException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\TextPart;
use Symfony\Component\Mime\RawMessage;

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

    private int $cursor = -1;

    /**
     * @param TransportInterface[] $transports
     * @param bool                 $retryUnconfirmed Whether to try the next transport when the previous one may have accepted the message, at the risk of sending it twice
     */
    public function __construct(
        private array $transports,
        private int $retryPeriod = 60,
        private LoggerInterface $logger = new NullLogger(),
        private bool $retryUnconfirmed = true,
    ) {
        if (!$transports) {
            throw new TransportException(\sprintf('"%s" must have at least one transport configured.', static::class));
        }

        $this->transports = array_values($transports);
        $this->deadTransports = new \SplObjectStorage();
        $this->triedTransports = new \SplObjectStorage();
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (RawMessage::class === $message::class && 1 < \count($this->transports)) {
            // Generators and non-seekable streams can only be read once.
            $message = new RawMessage($message->toString());
        } elseif ($message instanceof Email && 1 < \count($this->transports)) {
            $message = clone $message;
            if (\is_resource($text = $message->getTextBody()) && !stream_get_meta_data($text)['seekable']) {
                $message->text((new TextPart($text))->getBody(), $message->getTextCharset());
            }
            if (\is_resource($html = $message->getHtmlBody()) && !stream_get_meta_data($html)['seekable']) {
                $message->html((new TextPart($html))->getBody(), $message->getHtmlCharset());
            }
        }

        $exception = null;
        $triedTransports = $this->triedTransports = new \SplObjectStorage();

        if (!$transport = $this->getNextTransport()) {
            $this->deadTransports = new \SplObjectStorage();
            $transport = $this->getNextTransport();
        }

        for (; $transport; $transport = $this->getNextTransport()) {
            $this->triedTransports[$transport] = true;

            try {
                return $transport->send(clone $message, $envelope);
            } catch (TransportExceptionInterface $e) {
                $exception ??= new TransportException('All transports failed.');
                $exception->appendDebug(\sprintf("Transport \"%s\": %s\n", $transport, $e->getDebug()));
                $this->logger->error(\sprintf('Transport "%s" failed.', $transport), ['exception' => $e]);
                $this->deadTransports[$transport] = $this->now();
                // A nested send can replace the set of transports tried for this message.
                $this->triedTransports = $triedTransports;

                if (!$this->retryUnconfirmed && $e instanceof UnconfirmedDeliveryException) {
                    throw $e;
                }
            }
        }

        throw $exception ?? new TransportException('No transports found.');
    }

    public function __toString(): string
    {
        return $this->getNameSymbol().'('.implode(' ', \array_map('strval', $this->transports)).')';
    }

    public function stop(): void
    {
        foreach ($this->transports as $transport) {
            if ($transport instanceof SmtpTransport || $transport instanceof SendmailTransport || $transport instanceof self) {
                $transport->stop();
            }
        }
    }

    /**
     * Rotates the transport list around and returns the first instance.
     */
    protected function getNextTransport(): ?TransportInterface
    {
        if (-1 === $this->cursor) {
            $this->cursor = $this->getInitialCursor();
        }

        $cursor = $this->cursor;
        while (true) {
            $transport = $this->transports[$cursor];

            if (!$this->isTransportDead($transport)) {
                break;
            }

            if (!$this->triedTransports->offsetExists($transport) && ($this->now() - $this->deadTransports[$transport]) > $this->retryPeriod) {
                unset($this->deadTransports[$transport]);

                break;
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
        return 'roundrobin';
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
