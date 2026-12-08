<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Trello;

use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author https://github.com/kevinonthebit
 *
 * @see https://developer.atlassian.com/cloud/trello/rest/api-group-cards/#api-cards-post
 */
final class TrelloTransport extends AbstractTransport
{
    protected const string HOST = 'api.trello.com';
    private const string PATH = '/1';

    public function __construct(
        #[\SensitiveParameter] private string $apiKey,
        #[\SensitiveParameter] private string $token,
        private ?string $idList = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        $query = null !== $this->idList && '' !== $this->idList ? '?'.http_build_query(['id_list' => $this->idList], '', '&') : '';

        return \sprintf('trello://%s%s', $this->getEndpoint(), $query);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof ChatMessage
            && (null === $message->getOptions() || $message->getOptions() instanceof TrelloOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof ChatMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, ChatMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof TrelloOptions) {
            throw new UnsupportedOptionsException(__CLASS__, TrelloOptions::class, $options);
        }

        $payload = $options?->toArray() ?? [];
        $payload['idList'] = (string) ($payload['idList'] ?? $this->idList);
        $payload['name'] ??= $message->getSubject();

        if (!isset($payload['desc']) && '' !== $content = $message->getNotification()?->getContent() ?? '') {
            $payload['desc'] = $content;
        }

        if ('' === $payload['idList']) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the DSN "id_list" query parameter or the "%s" message options "idList".', self::class, TrelloOptions::class));
        }

        $endpoint = \sprintf('%s://%s%s/cards', $this->getHttpScheme(), $this->getEndpoint(), self::PATH);

        $response = $this->client->request('POST', $endpoint, [
            /* @see https://developer.atlassian.com/cloud/trello/guides/rest-api/authorization/ */
            'headers' => [
                'Accept' => 'application/json',
                'Authorization' => \sprintf('OAuth oauth_consumer_key="%s", oauth_token="%s"', $this->apiKey, $this->token),
            ],
            'json' => $payload,
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote Trello server.', $response, 0, $e);
        }

        try {
            $data = $response->toArray(false);
            $error = $data['message'] ?? null;
        } catch (DecodingExceptionInterface) {
            $data = [];
            $error = trim($response->getContent(false));
        }

        if (200 !== $statusCode) {
            $errorMessage = \sprintf('Unable to create the Trello card (status code: %d)', $statusCode);

            if (\is_string($error) && '' !== $error) {
                $errorMessage .= \sprintf(': "%s"', $error);

                if (\is_string($data['error'] ?? null)) {
                    $errorMessage .= \sprintf(' (error code: "%s")', $data['error']);
                }
            }

            throw new TransportException($errorMessage.'.', $response);
        }

        if (!\is_scalar($data['id'] ?? null)) {
            throw new TransportException('Unable to create the Trello card: the response contains no card ID.', $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);
        $sentMessage->setMessageId((string) $data['id']);

        return $sentMessage;
    }
}
