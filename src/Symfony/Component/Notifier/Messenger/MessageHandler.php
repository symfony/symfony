<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Messenger;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnregisteredRecipientException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class MessageHandler
{
    public function __construct(
        private TransportInterface $transport,
    ) {
    }

    public function __invoke(MessageInterface $message): ?SentMessage
    {
        try {
            return $this->transport->send($message);
        } catch (UnregisteredRecipientException $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        } catch (TransportException $e) {
            if (null === $delay = $this->getRetryDelay($e->getResponse())) {
                throw $e;
            }

            throw new RecoverableMessageHandlingException($e->getMessage(), 0, $e, $delay);
        }
    }

    /**
     * Returns the delay that the provider asks for when it rate limits a message, in milliseconds.
     */
    private function getRetryDelay(ResponseInterface $response): ?int
    {
        // unlike getStatusCode(), getInfo() doesn't throw when the provider could not be reached
        if (429 !== $response->getInfo('http_code') || null === $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null) {
            return null;
        }

        if (is_numeric($retryAfter)) {
            return 0 <= $retryAfter ? (int) min(\PHP_INT_MAX, ceil(1000 * $retryAfter)) : null;
        }

        $date = \DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $retryAfter, new \DateTimeZone('UTC'));
        if (false === $date || false !== \DateTimeImmutable::getLastErrors()) {
            return null;
        }

        // a date in the past gives no useful delay
        return 0 < ($delay = $date->getTimestamp() - time()) ? (int) min(\PHP_INT_MAX, 1000 * $delay) : null;
    }
}
