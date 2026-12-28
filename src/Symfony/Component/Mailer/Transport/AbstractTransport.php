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

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\FailedMessageEvent;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\Exception\LogicException;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\BodyRendererInterface;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
abstract class AbstractTransport implements TransportInterface
{
    private LoggerInterface $logger;
    private float $rate = 0;
    private float $lastSent = 0;
    private ?RateLimiterFactoryInterface $rateLimiterFactory = null;

    public function __construct(
        private ?EventDispatcherInterface $dispatcher = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Sets the maximum number of messages to send per second (0 to disable).
     *
     * @return $this
     */
    public function setMaxPerSecond(float $rate): static
    {
        if (0 >= $rate) {
            $rate = 0;
        }

        $this->rate = $rate;
        $this->lastSent = 0;

        return $this;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $message = clone $message;
        $envelope = null !== $envelope ? clone $envelope : Envelope::create($message);
        $rateLimiter = $this->rateLimiterFactory?->create();

        try {
            if (!$this->dispatcher) {
                $this->ensureRemoteTemplateSupport($message);
                $message = $this->mapTracking($message);
                $sentMessage = new SentMessage($message, $envelope);

                $rateLimiter?->consume(1)->ensureAccepted();

                $this->doSend($sentMessage);

                return $sentMessage;
            }

            $event = new MessageEvent($message, $envelope, (string) $this);
            $this->dispatcher->dispatch($event);
            if ($event->isRejected()) {
                return null;
            }

            $envelope = $event->getEnvelope();
            $message = $event->getMessage();

            if ($message instanceof TemplatedEmail && !$message->isRendered()) {
                throw new LogicException(\sprintf('You must configure a "%s" when a "%s" instance has a text or HTML template set.', BodyRendererInterface::class, get_debug_type($message)));
            }

            $this->ensureRemoteTemplateSupport($message);

            // after the listeners, as they can add the default tracking flags
            $message = $this->mapTracking($message);
            $sentMessage = new SentMessage($message, $envelope);

            try {
                $rateLimiter?->consume(1)->ensureAccepted();

                $this->doSend($sentMessage);
            } catch (\Throwable $error) {
                $this->dispatcher->dispatch(new FailedMessageEvent($message, $error));
                $this->checkThrottling();

                throw $error;
            }

            $this->dispatcher->dispatch(new SentMessageEvent($sentMessage));

            return $sentMessage;
        } finally {
            $this->checkThrottling();
        }
    }

    /**
     * Sets the rate limiter used to throttle the messages sent by this transport.
     *
     * When the limit is exceeded, send() throws a RateLimitExceededException.
     *
     * @return $this
     */
    public function setRateLimiterFactory(RateLimiterFactoryInterface $rateLimiterFactory): static
    {
        $this->rateLimiterFactory = $rateLimiterFactory;

        return $this;
    }

    abstract protected function doSend(SentMessage $message): void;

    /**
     * @param Address[] $addresses
     *
     * @return string[]
     */
    protected function stringifyAddresses(array $addresses): array
    {
        return \array_map(static fn (Address $a) => $a->toString(), $addresses);
    }

    protected function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Replaces the X-Track header with the headers of the provider, for the transports that send the flags this way.
     */
    protected function addTrackingHeaders(Headers $headers): void
    {
    }

    private function mapTracking(RawMessage $message): RawMessage
    {
        if (!$message instanceof Message || !$message->getHeaders()->has(TrackingHeader::NAME)) {
            return $message;
        }

        $message = clone $message;
        $this->addTrackingHeaders($message->getHeaders());

        return $message;
    }

    private function ensureRemoteTemplateSupport(RawMessage $message): void
    {
        if ($message instanceof RemoteTemplateEmail && null !== $message->getRemoteTemplate() && !$this instanceof RemoteTemplateTransportInterface) {
            throw new LogicException(\sprintf('The "%s" transport does not support sending emails rendered from a remote template.', get_debug_type($this)));
        }
    }

    private function checkThrottling(): void
    {
        if (0 == $this->rate) {
            return;
        }

        $clock = class_exists(Clock::class) ? Clock::get() : null;
        $sleep = (1 / $this->rate) - (self::now($clock) - $this->lastSent);
        if (0 < $sleep) {
            $this->logger->debug(\sprintf('Email transport "%s" sleeps for %.2f seconds', __CLASS__, $sleep));
            if ($clock) {
                $clock->sleep($sleep);
            } else {
                usleep((int) ($sleep * 1000000));
            }
        }
        $this->lastSent = self::now($clock);
    }

    private static function now(?ClockInterface $clock): float
    {
        if (null === $clock) {
            return microtime(true);
        }

        $now = $clock->now();

        return \PHP_INT_SIZE >= 8 ? $now->getTimestamp() + $now->getMicrosecond() / 1e6 : (float) $now->format('U.u');
    }
}
