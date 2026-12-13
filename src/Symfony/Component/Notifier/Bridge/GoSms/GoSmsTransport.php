<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GoSms;

use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedMessageTypeException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Roman Ondráček <mail@romanondracek.cz>
 */
final class GoSmsTransport extends AbstractTransport
{
    protected const HOST = 'app.gosms.eu';

    private ?string $accessToken = null;
    private int $accessTokenExpiresAt = 0;

    public function __construct(
        private readonly string $clientId,
        #[\SensitiveParameter] private readonly string $clientSecret,
        private readonly int $channel,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
        private readonly ?CacheInterface $cache = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        return \sprintf('gosms://%s?channel=%d', $this->getEndpoint(), $this->channel);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof SmsMessage && (null === $message->getOptions() || $message->getOptions() instanceof GoSmsOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof SmsMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, SmsMessage::class, $message);
        }

        if (null !== ($options = $message->getOptions()) && !$options instanceof GoSmsOptions) {
            throw new UnsupportedOptionsException(__CLASS__, GoSmsOptions::class, $options);
        }

        $body = [
            'message' => $message->getSubject(),
            'recipients' => $message->getPhone(),
            'channel' => $this->channel,
            ...$options?->toArray() ?? [],
        ];

        $response = $this->sendMessage($body);

        if (401 === $response->getStatusCode()) {
            // The access token has been revoked, the message is sent again with a new one
            $this->accessToken = null;
            $this->cache?->delete($this->getAccessTokenCacheKey());
            $response = $this->sendMessage($body);
        }

        if (201 !== $response->getStatusCode()) {
            throw new TransportException(\sprintf('Unable to send the SMS: "%s".', $this->getErrorMessage($response)), $response);
        }

        try {
            $content = $response->toArray();
        } catch (DecodingExceptionInterface $e) {
            throw new TransportException('Unable to send the SMS: invalid response.', $response, 0, $e);
        }

        if ([] !== ($content['recipients']['invalid'] ?? [])) {
            throw new TransportException(\sprintf('Unable to send the SMS: invalid recipients "%s".', implode('", "', $content['recipients']['invalid'])), $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);

        if (isset($content['link']) && preg_match('{/messages/([^/]+)$}', $content['link'], $matches)) {
            $sentMessage->setMessageId($matches[1]);
        }

        return $sentMessage;
    }

    private function sendMessage(array $body): ResponseInterface
    {
        $response = $this->client->request('POST', \sprintf('%s://%s/api/v1/messages', $this->getHttpScheme(), $this->getEndpoint()), [
            'auth_bearer' => $this->getAccessToken(),
            'json' => $body,
        ]);

        try {
            $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote GoSMS server.', $response, 0, $e);
        }

        return $response;
    }

    private function getAccessToken(): string
    {
        if (null !== $this->cache) {
            return $this->cache->get($this->getAccessTokenCacheKey(), function (ItemInterface $item): string {
                [$accessToken, $lifetime] = $this->requestAccessToken();
                $item->expiresAfter($lifetime);

                return $accessToken;
            });
        }

        if (null === $this->accessToken || time() >= $this->accessTokenExpiresAt) {
            [$this->accessToken, $lifetime] = $this->requestAccessToken();
            $this->accessTokenExpiresAt = time() + $lifetime;
        }

        return $this->accessToken;
    }

    private function getAccessTokenCacheKey(): string
    {
        return 'gosms.access_token.'.hash('xxh128', implode("\0", [$this->getEndpoint(), $this->clientId, $this->clientSecret]));
    }

    /**
     * @return array{string, int} The access token and its lifetime in seconds
     */
    private function requestAccessToken(): array
    {
        $response = $this->client->request('POST', \sprintf('%s://%s/oauth/v2/token', $this->getHttpScheme(), $this->getEndpoint()), [
            'body' => [
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'grant_type' => 'client_credentials',
            ],
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote GoSMS server.', $response, 0, $e);
        }

        if (200 !== $statusCode) {
            throw new TransportException(\sprintf('Unable to get the GoSMS access token: "%s".', $this->getErrorMessage($response)), $response);
        }

        try {
            $content = $response->toArray();
        } catch (DecodingExceptionInterface $e) {
            throw new TransportException('Unable to get the GoSMS access token: invalid response.', $response, 0, $e);
        }

        if (!\is_string($content['access_token'] ?? null)) {
            throw new TransportException('Unable to get the GoSMS access token: invalid response.', $response);
        }

        // The token is renewed a minute before it expires
        return [$content['access_token'], max(0, (int) ($content['expires_in'] ?? 3600) - 60)];
    }

    private function getErrorMessage(ResponseInterface $response): string
    {
        try {
            $content = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            return $response->getContent(false);
        }

        if (isset($content['error_description'])) {
            return $content['error_description'];
        }

        if (isset($content['title'])) {
            $details = array_filter([$content['detail'] ?? null, ...($content['errors'] ?? [])], \is_string(...));

            return $content['title'].([] !== $details ? ' ('.implode(', ', $details).')' : '');
        }

        return $response->getContent(false);
    }
}
