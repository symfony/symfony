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
 * @see https://docs.github.com/en/graphql/reference/discussions#mutation-creatediscussion
 */
final class GithubDiscussionTransport extends AbstractTransport
{
    protected const string HOST = 'api.github.com';
    /**
     * @see https://docs.github.com/en/graphql/guides/forming-calls-with-graphql#the-graphql-endpoint
     */
    private const string PATH = '/graphql';

    public function __construct(
        #[\SensitiveParameter] private string $accessToken,
        private ?string $repositoryId = null,
        private ?string $categoryId = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString()
    {
        $options = array_filter([
            'repository_id' => $this->repositoryId,
            'category_id' => $this->categoryId,
        ]);

        $query = $options
            ? '?'.http_build_query($options, '', '&')
            : '';

        return \sprintf('github+discussion://%s%s', $this->getEndpoint().self::PATH, $query);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof ChatMessage
            && (null === $message->getOptions() || $message->getOptions() instanceof GithubDiscussionOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof ChatMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, ChatMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof GithubDiscussionOptions) {
            throw new UnsupportedOptionsException(__CLASS__, GithubDiscussionOptions::class, $options);
        }

        $options = $message->getOptions()?->toArray() ?? [];
        $payload = [
            'repositoryId' => $options['repositoryId'] ?? $this->repositoryId,
            'categoryId' => $options['categoryId'] ?? $this->categoryId,
            'title' => $options['title'] ?? $message->getSubject(),
            'body' => $options['body'] ?? $message->getNotification()?->getContent(),
            'clientMutationId' => $options['clientMutationId'] ?? null,
        ];

        $this->validatePayload($payload);
        $response = $this->request('POST', $payload);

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

        /*
         * @see https://graphql.org/learn/response/#errors
         * @see https://graphql.org/learn/debug-errors/#how-to-debug-3
         */
        if (200 === $statusCode && isset($data['errors'])) {
            throw new TransportException(\sprintf('Unable to create the GitHub discussion: "%s".', $data['errors'][0]['message']), $response);
        }

        if (400 <= $statusCode) {
            $errorMessage = \sprintf('Unable to create the GitHub discussion (status code: %d): "%s".', $statusCode, $data['message'] ?? '');
            throw new TransportException($errorMessage, $response);
        }

        if (!\is_scalar($data['data']['createDiscussion']['discussion']['id'] ?? null)) {
            throw new TransportException('Unable to create the GitHub discussion: the response contains no discussion id.', $response);
        }

        $sentMessage = new SentMessage($message, (string) $this);
        $sentMessage->setMessageId($data['data']['createDiscussion']['discussion']['id']);

        return $sentMessage;
    }

    private function validatePayload(array $payload): void
    {
        if (!is_numeric($payload['repositoryId']) && !$payload['repositoryId']) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the DSN "repository_id" query parameter or the "%s" message options "repositoryId".', self::class, GithubDiscussionOptions::class));
        }

        if (!is_numeric($payload['categoryId']) && !$payload['categoryId']) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the DSN "category_id" query parameter or the "%s" message options "categoryId".', self::class, GithubDiscussionOptions::class));
        }

        if (!is_numeric($payload['title']) && !$payload['title']) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "title" to be a non-empty string.', self::class, ChatMessage::class, GithubDiscussionOptions::class));
        }

        if (!is_numeric($payload['body']) && !$payload['body']) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the "%s" message notification "content" or the "%s" message options "body" to be a non-empty string.', self::class, ChatMessage::class, GithubDiscussionOptions::class));
        }
    }

    private function request(string $method, array $payload = []): ResponseInterface
    {
        $url = \sprintf('%s://%s', $this->getHttpScheme(), $this->getEndpoint().self::PATH);

        /* @see https://docs.github.com/en/graphql/guides/using-the-graphql-api-for-discussions#mutations */
        $mutation = 'mutation($input: CreateDiscussionInput!) { createDiscussion(input: $input) { discussion { id } } }';
        /* @see https://graphql.org/learn/queries/#variables */
        $variables = ['input' => array_filter($payload, static fn ($value) => null !== $value)];

        $options = [
            /* @see https://docs.github.com/en/graphql/guides/forming-calls-with-graphql#communicating-with-graphql */
            'auth_bearer' => $this->accessToken,
            'headers' => ['Accept' => 'application/json'],
            'json' => [
                'query' => $mutation,
                'variables' => $variables,
            ],
        ];

        return $this->client->request($method, $url, $options);
    }
}
