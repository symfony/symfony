<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Kudosity;

use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Tony Becker <tony.becker@kudosity.com>
 */
final class KudosityTransport extends AbstractTransport
{
    protected const HOST = 'api.transmitmessage.com';

    public function __construct(
        #[\SensitiveParameter] private string $apiKey,
        private string $from,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        return \sprintf('kudosity://%s?from=%s', $this->getEndpoint(), urlencode($this->from));
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof SmsMessage && (null === $message->getOptions() || $message->getOptions() instanceof KudosityOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof SmsMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, SmsMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof KudosityOptions) {
            throw new UnsupportedOptionsException(__CLASS__, KudosityOptions::class, $options);
        }

        $body = [
            'recipient' => ltrim($message->getPhone(), '+'),
            'sender' => ltrim($message->getFrom() ?: $this->from, '+'),
            'message' => $message->getSubject(),
        ];

        $body += $options?->toArray() ?? [];

        $endpoint = \sprintf('%s://%s/v2/sms', $this->getHttpScheme(), $this->getEndpoint());
        $response = $this->client->request('POST', $endpoint, [
            'headers' => [
                'x-api-key' => $this->apiKey,
                'Accept' => 'application/json',
            ],
            'json' => $body,
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote Kudosity server.', $response, 0, $e);
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            try {
                $error = $response->toArray(false);
            } catch (\JsonException) {
                $error = [];
            }

            throw new TransportException(\sprintf('Unable to send the SMS: "%s" (%d).', $error['message'] ?? $error['status'] ?? 'Unknown reason', $statusCode), $response);
        }

        $success = $response->toArray(false);

        $sentMessage = new SentMessage($message, (string) $this);
        if (isset($success['id'])) {
            $sentMessage->setMessageId((string) $success['id']);
        }

        return $sentMessage;
    }
}
