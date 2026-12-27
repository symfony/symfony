<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gotify;

use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author searchformyusername <https://github.com/searchformyusername>
 */
final class GotifyTransport extends AbstractTransport
{
    public function __construct(
        #[\SensitiveParameter] private string $token,
        private ?string $path = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        return \sprintf('gotify://%s', $this->getEndpoint());
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof PushMessage && (null === $message->getOptions() || $message->getOptions() instanceof GotifyOptions);
    }

    /**
     * @see https://gotify.net/api-docs#/message/createMessage
     */
    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof PushMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, PushMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof GotifyOptions) {
            throw new UnsupportedOptionsException(__CLASS__, GotifyOptions::class, $options);
        }

        if (!$options && $notification = $message->getNotification()) {
            $options = GotifyOptions::fromNotification($notification);
        }

        $payload = $options?->toArray() ?? [];

        // Gotify rejects an empty message and uses the name of the application when the title is missing
        if ('' === $message->getContent()) {
            $payload['message'] = $message->getSubject();
        } else {
            $payload['title'] = $message->getSubject();
            $payload['message'] = $message->getContent();
        }

        $response = $this->client->request('POST', \sprintf('%s://%s/message', $this->getHttpScheme(), $this->getEndpoint()), [
            'headers' => ['X-Gotify-Key' => $this->token],
            'json' => $payload,
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote Gotify server.', $response, 0, $e);
        }

        try {
            $result = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            $result = [];
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not read the response of the remote Gotify server.', $response, 0, $e);
        }

        if (200 !== $statusCode) {
            $error = \is_string($result['errorDescription'] ?? null) ? \sprintf(': "%s"', $result['errorDescription']) : '';

            throw new TransportException(\sprintf('Unable to send the Gotify message (status code: %d)%s.', $statusCode, $error), $response);
        }

        if (!\is_scalar($messageId = $result['id'] ?? null)) {
            throw new TransportException('Unable to send the Gotify message: the response contains no message ID.', $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);
        $sentMessage->setMessageId((string) $messageId);

        return $sentMessage;
    }

    protected function getEndpoint(): string
    {
        return rtrim(parent::getEndpoint().$this->path, '/');
    }
}
