<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gitlab;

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
 * @see https://docs.gitlab.com/api/issues/#create-an-issue
 */
final class GitlabTransport extends AbstractTransport
{
    protected const string HOST = 'gitlab.com';
    private const string PATH = '/api/v4';

    public function __construct(
        #[\SensitiveParameter] private string $accessToken,
        private ?string $projectId = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        $query = null !== $this->projectId && '' !== $this->projectId ? '?'.http_build_query(['project_id' => $this->projectId], '', '&') : '';

        return \sprintf('gitlab://%s%s', $this->getEndpoint(), $query);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof ChatMessage
            && (null === $message->getOptions() || $message->getOptions() instanceof GitlabOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof ChatMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, ChatMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof GitlabOptions) {
            throw new UnsupportedOptionsException(__CLASS__, GitlabOptions::class, $options);
        }

        $payload = $options?->toArray() ?? [];
        $projectId = (string) ($payload['id'] ?? $this->projectId);
        unset($payload['id']);
        $payload['title'] ??= $message->getSubject();

        if (!isset($payload['description']) && '' !== $content = $message->getNotification()?->getContent() ?? '') {
            $payload['description'] = $content;
        }

        if ('' === $projectId) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the DSN "project_id" query parameter or the "%s" message options "projectId".', self::class, GitlabOptions::class));
        }

        if ('' === (string) $payload['title']) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "title" to be a non-empty string.', self::class, ChatMessage::class, GitlabOptions::class));
        }

        /* @see https://docs.gitlab.com/api/rest/#namespaced-paths */
        $endpoint = \sprintf('%s://%s%s/projects/%s/issues', $this->getHttpScheme(), $this->getEndpoint(), self::PATH, rawurlencode($projectId));

        $response = $this->client->request('POST', $endpoint, [
            /* @see https://docs.gitlab.com/api/rest/authentication/ */
            'auth_bearer' => $this->accessToken,
            'headers' => ['Accept' => 'application/json'],
            'json' => $payload,
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote GitLab server.', $response, 0, $e);
        }

        try {
            $data = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            $data = [];
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote GitLab server.', $response, 0, $e);
        }

        if (201 !== $statusCode) {
            throw new TransportException(\sprintf('Unable to create the GitLab issue (status code: %d)%s.', $statusCode, $this->formatError($data)), $response);
        }

        if (!\is_scalar($data['id'] ?? null)) {
            throw new TransportException('Unable to create the GitLab issue: the response contains no issue ID.', $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);
        $sentMessage->setMessageId((string) $data['id']);

        return $sentMessage;
    }

    private function formatError(array $data): string
    {
        $error = $data['error'] ?? $data['message'] ?? null;

        if (\is_string($error)) {
            return \sprintf(': "%s"', $error);
        }

        if (!\is_array($error)) {
            return '';
        }

        $invalidFields = [];
        foreach ($error as $field => $messages) {
            $invalidFields[] = \sprintf('"%s" (errors: "%s")', $field, implode('", "', (array) $messages));
        }

        return '. Invalid fields: '.implode(', ', $invalidFields);
    }
}
