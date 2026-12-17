<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Jira;

use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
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
 * @see https://developer.atlassian.com/cloud/jira/platform/rest/v3/api-group-issues/#api-rest-api-3-issue-post
 */
final class JiraTransport extends AbstractTransport
{
    protected const string HOST = 'api.atlassian.com';
    private const string API_VERSION = '3';

    public function __construct(
        #[\SensitiveParameter] private readonly string $cloudId,
        #[\SensitiveParameter] private readonly string $token,
        private readonly ?string $email = null,
        private ?string $projectId = null,
        private readonly ?string $projectKey = null,
        private readonly ?string $issueTypeId = null,
        private readonly ?string $issueTypeName = null,
        private ?LoggerInterface $logger = null,
        ?HttpClientInterface $client = null,
        ?EventDispatcherInterface $dispatcher = null,
    ) {
        parent::__construct($client, $dispatcher);
    }

    public function __toString(): string
    {
        $options = array_filter([
            'project_id' => $this->projectId,
            'project_key' => $this->projectKey,
            'issue_type_id' => $this->issueTypeId,
            'issue_type_name' => $this->issueTypeName,
        ]);

        $query = $options
            ? '?'.http_build_query($options, '', '&')
            : '';

        return \sprintf('jira://%s%s', $this->getEndpoint(), $query);
    }

    public function supports(MessageInterface $message): bool
    {
        return $message instanceof ChatMessage
            && (null === $message->getOptions() || $message->getOptions() instanceof JiraOptions);
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if (!$message instanceof ChatMessage) {
            throw new UnsupportedMessageTypeException(__CLASS__, ChatMessage::class, $message);
        }

        if (($options = $message->getOptions()) && !$options instanceof JiraOptions) {
            throw new UnsupportedOptionsException(__CLASS__, JiraOptions::class, $options);
        }

        $payload = $options?->toArray() ?? [];
        $payload['fields']['project'] ??= array_filter(['id' => $this->projectId, 'key' => $this->projectKey]);
        $payload['fields']['issuetype'] ??= array_filter(['id' => $this->issueTypeId, 'name' => $this->issueTypeName]);
        $payload['fields']['summary'] ??= $message->getSubject();

        if (!isset($payload['fields']['description']) && '' !== $content = $message->getNotification()?->getContent() ?? '') {
            $payload['fields']['description'] = $this->formatDescription($content);
        }

        if ('' === ($payload['fields']['project']['id'] ?? $payload['fields']['project']['key'] ?? '')) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires the DSN "project_id" and/or "project_key" query parameter, or the "%s" message options "fields[\'project\'][\'id\']" and/or "fields[\'project\'][\'key\']" to be a non-empty string.', self::class, JiraOptions::class));
        }

        if ('' === ($payload['fields']['issuetype']['id'] ?? $payload['fields']['issuetype']['name'] ?? '')) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires the DSN "issue_type_id" and/or "issue_type_name" query parameter, or the "%s" message options "fields[\'issuetype\'][\'id\']" and/or "fields[\'issuetype\'][\'name\']" to be a non-empty string.', self::class, JiraOptions::class));
        }

        if ('' === ($payload['fields']['summary'] ?? '')) {
            throw new InvalidArgumentException(\sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "fields[\'summary\']" to be a non-empty string.', self::class, ChatMessage::class, JiraOptions::class));
        }

        $attachments = $payload['fields']['attachment'] ?? [];
        unset($payload['fields']['attachment']);

        $query = $options?->getUpdateHistory() ? '?'.http_build_query(['updateHistory' => true], '', '&') : '';
        $endpoint = \sprintf('%s/issue%s', $this->getBaseEndpoint(), $query);

        $response = $this->client->request('POST', $endpoint, $this->getAuthOptions() + [
            'headers' => ['Accept' => 'application/json'],
            'json' => $payload,
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote Jira server.', $response, 0, $e);
        }

        try {
            $data = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            $data = [];
        } catch (TransportExceptionInterface $e) {
            throw new TransportException('Could not reach the remote Jira server.', $response, 0, $e);
        }

        /* @see https://developer.atlassian.com/cloud/jira/platform/rest/v3/api-group-issues/#api-rest-api-3-issue-post-response */
        if (201 !== $statusCode) {
            throw new TransportException(\sprintf('Unable to create the Jira issue (status code: %d)%s.', $statusCode, $this->formatErrorMessages($data)), $response);
        }

        if (!\is_scalar($issueId = $data['id'] ?? null)) {
            throw new TransportException('Unable to create the Jira issue: the response contains no issue ID.', $response);
        }

        if (isset($data['transition']['status']) && 200 !== $data['transition']['status']) {
            $this->logger?->error(\sprintf('Unable to apply transition to the created Jira issue (status code: %d)%s.', $data['transition']['status'], $this->formatErrorMessages($data['transition']['errorCollection'] ?? [])));
        }

        if (isset($data['watchers']['status']) && 200 !== $data['watchers']['status']) {
            $this->logger?->error(\sprintf('Unable to add watchers to the created Jira issue (status code: %d)%s.', $data['watchers']['status'], $this->formatErrorMessages($data['watchers']['errorCollection'] ?? [])));
        }

        foreach ($attachments as $attachment) {
            $this->addAttachment($issueId, $attachment);
        }

        $sentMessage = new SentMessage($message, (string) $this);
        $sentMessage->setMessageId((string) $data['id']);

        return $sentMessage;
    }

    /**
     * @see https://developer.atlassian.com/cloud/jira/platform/apis/document/structure/
     */
    private function formatDescription(string $description): array
    {
        return [
            'version' => 1,
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'paragraph',
                    'content' => [
                        [
                            'type' => 'text',
                            'text' => $description,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @see https://developer.atlassian.com/cloud/jira/platform/rest/v3/api-group-issue-attachments/#api-rest-api-3-issue-issueidorkey-attachments-post
     */
    private function addAttachment(string $issueId, File $attachment): void
    {
        $endpoint = \sprintf('%s/issue/%s/attachments', $this->getBaseEndpoint(), $issueId);

        $formDataPart = new FormDataPart(['file' => new DataPart($attachment)]);
        $headers = [
            'Accept: application/json',
            'X-Atlassian-Token: no-check',
        ];
        foreach ($formDataPart->getPreparedHeaders()->all() as $header) {
            $headers[] = $header->toString();
        }

        $response = $this->client->request('POST', $endpoint, $this->getAuthOptions() + [
            'headers' => $headers,
            'body' => $formDataPart->bodyToIterable(),
        ]);

        try {
            $statusCode = $response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            $this->logger?->error('Could not reach the remote Jira server. Tried to add attachment.', ['exception' => $e]);

            return;
        }

        try {
            $data = $response->toArray(false);
        } catch (DecodingExceptionInterface|TransportExceptionInterface) {
            $data = [];
        }

        if (200 !== $statusCode) {
            $this->logger?->error(\sprintf('Unable to add attachment to the created Jira issue (status code: %d)%s.', $statusCode, $this->formatErrorMessages($data)));
        }
    }

    private function formatErrorMessages(array $data): string
    {
        $errorMessages = isset($data['errorMessages'])
            ? array_map(static fn ($message) => \sprintf('"%s"', $message), $data['errorMessages'])
            : null;

        if (!$errorMessages && isset($data['errors'])) {
            foreach ($data['errors'] as $field => $error) {
                $errorMessages[] = \sprintf('"%s" (error: "%s")', $field, $error);
            }
        }

        $errorMessages ??= isset($data['detail']) ? [\sprintf('"%s"', $data['detail'])] : null;
        $errorMessages ??= isset($data['message']) ? [\sprintf('"%s"', $data['message'])] : null;

        return $errorMessages
            ? \sprintf(': %s', implode(', ', $errorMessages))
            : '';
    }

    /**
     * @see https://developer.atlassian.com/cloud/jira/platform/rest/v3/intro/#other-integrations
     */
    private function getBaseEndpoint(): string
    {
        return \sprintf('%s://%s/ex/jira/%s/rest/api/%s', $this->getHttpScheme(), $this->getEndpoint(), $this->cloudId, self::API_VERSION);
    }

    /**
     * @see https://developer.atlassian.com/cloud/jira/platform/basic-auth-for-rest-apis/
     * @see https://support.atlassian.com/user-management/docs/manage-api-tokens-for-service-accounts/
     */
    private function getAuthOptions(): array
    {
        return null !== $this->email ? ['auth_basic' => [$this->email, $this->token]] : ['auth_bearer' => $this->token];
    }
}
