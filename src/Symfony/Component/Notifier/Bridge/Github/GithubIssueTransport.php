<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Github;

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
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author https://github.com/kevinonthebit
 *
 * @see https://docs.github.com/en/rest/issues/issues?apiVersion=2026-03-10#create-an-issue
 */
final class GithubIssueTransport extends AbstractTransport
{
    protected const string HOST = 'api.github.com';

    public function __construct(
        #[\SensitiveParameter] private string $accessToken,
        private ?string $apiVersion = null,
        private ?string $repository = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString()
    {
        $options = array_filter([
            'api_version' => $this->apiVersion,
            'repository' => $this->repository,
        ]);

        $query = $options
            ? '?'.http_build_query($options, '', '&')
            : '';

        return \sprintf('github://%s%s', $this->getEndpoint(), $query);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof ChatMessage
            && (null === $message->getOptions() || $message->getOptions() instanceof GithubIssueOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof ChatMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, ChatMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof GithubIssueOptions) {
            throw new UnsupportedOptionsException(__CLASS__, GithubIssueOptions::class, $options);
        }

        $repository = $message->getRecipientId() ?: $this->repository;

        if (!$repository) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the DSN "repository" query parameter or the "%s" message options "repository".', __CLASS__, GithubIssueOptions::class));
        }

        if (!preg_match('{^(?!\.\.?/)[\w.-]+/(?!\.\.?$)[\w.-]+$}', $repository)) {
            throw new InvalidArgumentException(\sprintf('The GitHub repository must be in the "owner/name" format, "%s" given.', $repository));
        }

        $path = "/repos/{$repository}/issues";
        $payload = $message->getOptions()?->toArray() ?? [];
        $payload['title'] ??= $message->getSubject();

        if (!is_numeric($payload['title']) && !$payload['title']) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "title" to be a non-empty string.', self::class, ChatMessage::class, GithubIssueOptions::class));
        }

        if (!isset($payload['body']) && '' !== $content = $message->getNotification()?->getContent() ?? '') {
            $payload['body'] = $content;
        }

        $response = $this->request('POST', $path, $payload);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote GitHub server.', $response, 0, $e);
        }

        try {
            $data = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            $data = [];
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote GitHub server.', $response, 0, $e);
        }

        if (400 <= $statusCode) {
            $errorMessage = \sprintf('Unable to create the GitHub issue (status code: %d)%s', $statusCode, isset($data['message']) ? ": \"{$data['message']}\"" : '');

            if (422 === $statusCode && \is_array($data['errors'] ?? null)) {
                $relatedFields = array_map(static fn ($error) => \is_array($error) ? \sprintf('"%s" (error code: "%s")', $error['field'] ?? '', $error['code'] ?? '') : $error, $data['errors']);
                $errorMessage .= '. Related fields: '.implode(', ', $relatedFields);
            }

            throw new TransportException($errorMessage.'.', $response);
        }

        if (!\is_scalar($data['id'] ?? null)) {
            throw new TransportException('Unable to create the GitHub issue: the response contains no issue id.', $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);
        $sentMessage->setMessageId($data['id']);

        return $sentMessage;
    }

    private function request(string $method, string $path, array $payload = []): ResponseInterface
    {
        $url = \sprintf('%s://%s%s', $this->getHttpScheme(), $this->getEndpoint(), $path);

        $options = [
            /* @see https://docs.github.com/en/rest/authentication/authenticating-to-the-rest-api?apiVersion=2026-03-10#about-authentication */
            'auth_bearer' => $this->accessToken,
            'headers' => ['Accept' => 'application/vnd.github.raw+json'],
            'json' => $payload,
        ];

        /* @see https://docs.github.com/en/rest/about-the-rest-api/api-versions?apiVersion=2026-03-10#specifying-an-api-version */
        if ($this->apiVersion) {
            $options['headers']['X-GitHub-Api-Version'] = $this->apiVersion;
        }

        return $this->client->request($method, $url, $options);
    }
}
