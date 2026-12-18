<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gitlab\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException as HttpClientTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Gitlab\GitlabOptions;
use Symfony\Component\Notifier\Bridge\Gitlab\GitlabTransport;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnsupportedOptionsException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\DesktopMessage;
use Symfony\Component\Notifier\Message\NullMessage;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Fixtures\TestOptions;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author https://github.com/kevinonthebit
 */
final class GitlabTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, string|int|null $projectId = null, ?string $host = null): GitlabTransport
    {
        return new GitlabTransport('access_token', $projectId, $client ?? new MockHttpClient())->setHost($host);
    }

    public static function toStringProvider(): iterable
    {
        yield 'No project ID.' => [
            'gitlab://gitlab.com',
            self::createTransport(),
        ];

        yield 'Provided project ID.' => [
            'gitlab://gitlab.com?project_id=123',
            self::createTransport(null, 123),
        ];

        yield 'Provided project path.' => [
            'gitlab://self-managed.com?project_id=foo%2Fbar',
            self::createTransport(null, 'foo/bar', 'self-managed.com'),
        ];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Foo')];
        yield [new ChatMessage('Foo', new GitlabOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new DesktopMessage('Foo', 'Bar')];
        yield [new DummyMessage()];
        yield [new NullMessage(new DummyMessage())];
        yield [new PushMessage('Foo', 'Bar')];
        yield [new SmsMessage('Foo', 'Bar')];
    }

    #[DataProvider('messageProvider')]
    public function testSend(ChatMessage $message, array $expected)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expected) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://gitlab.com/api/v4/projects/'.rawurlencode($expected['id']).'/issues', $url);

            $headers = $options['headers'];
            $this->assertContains('Authorization: Bearer access_token', $headers);
            $this->assertContains('Accept: application/json', $headers);
            $this->assertContains('Content-Type: application/json', $headers);

            $actualBody = json_decode($options['body'], true);
            $this->assertSame($expected['title'], $actualBody['title']);
            $this->assertArrayNotHasKey('id', $actualBody);

            $keys = ['assignee_id', 'assignee_ids', 'confidential', 'created_at', 'description', 'discussion_to_resolve', 'due_date', 'epic_id', 'iid', 'issue_type', 'labels', 'merge_request_to_resolve_discussions_of', 'milestone_id', 'milestone', 'severity', 'start_date', 'weight'];
            foreach ($keys as $key) {
                \array_key_exists($key, $expected)
                    ? $this->assertSame($expected[$key], $actualBody[$key])
                    : $this->assertArrayNotHasKey($key, $actualBody);
            }

            return new MockResponse('{"id":84,"iid":14}', ['http_code' => 201]);
        });

        $transport = $this->createTransport($client, '456');
        $sentMessage = $transport->send($message);

        $this->assertSame('84', $sentMessage->getMessageId());
    }

    public static function messageProvider(): iterable
    {
        yield 'Message options: all with the project ID.' => [
            new ChatMessage('Qux', new GitlabOptions()
                ->projectId('0')
                ->title('A')
                ->assigneeId(1)
                ->assigneeIds([7, 8])
                ->confidential(true)
                ->createdAt('2026-12-24T00:00:00Z')
                ->description('E')
                ->discussionToResolve('F')
                ->dueDate('2026-12-25')
                ->epicId(2)
                ->iid(3)
                ->issueType('G')
                ->labels('H,I')
                ->mergeRequestToResolveDiscussionsOf(4)
                ->milestoneId(5)
                ->milestone('J')
                ->severity('K')
                ->startDate('2026-12-25')
                ->weight(6),
            ),
            [
                'id' => '0',
                'title' => 'A',
                'assignee_id' => 1,
                'assignee_ids' => [7, 8],
                'confidential' => true,
                'created_at' => '2026-12-24T00:00:00Z',
                'description' => 'E',
                'discussion_to_resolve' => 'F',
                'due_date' => '2026-12-25',
                'epic_id' => 2,
                'iid' => 3,
                'issue_type' => 'G',
                'labels' => 'H,I',
                'merge_request_to_resolve_discussions_of' => 4,
                'milestone_id' => 5,
                'milestone' => 'J',
                'severity' => 'K',
                'start_date' => '2026-12-25',
                'weight' => 6,
            ],
        ];

        yield 'Message: title. Message options: project path, assignee IDs, and internal ID as a string.' => [
            new ChatMessage('Qux', new GitlabOptions()
                ->projectId('foo/bar')
                ->assigneeIds([7])
                ->iid('3'),
            ),
            [
                'id' => 'foo/bar',
                'title' => 'Qux',
                'assignee_ids' => [7],
                'iid' => '3',
            ],
        ];

        yield 'Message: title. Message options: project ID.' => [
            new ChatMessage('Qux', new GitlabOptions()->projectId('0')),
            [
                'id' => '0',
                'title' => 'Qux',
            ],
        ];

        yield 'DSN query parameters: project ID. Message: title. Message options: empty.' => [
            new ChatMessage('Qux', new GitlabOptions()),
            [
                'id' => '456',
                'title' => 'Qux',
            ],
        ];

        yield 'DSN query parameters: project ID. Message: title. Message options: none.' => [
            new ChatMessage('Qux'),
            [
                'id' => '456',
                'title' => 'Qux',
            ],
        ];

        yield 'DSN query parameters: project ID. Notification: title and description.' => [
            ChatMessage::fromNotification(new Notification('Foobar', ['chat/gitlab'])->content('Boom')),
            [
                'id' => '456',
                'title' => 'Foobar',
                'description' => 'Boom',
            ],
        ];

        yield 'DSN query parameters: project ID. Notification: description. Message options: milestone.' => [
            ChatMessage::fromNotification(new Notification('Foobar', ['chat/gitlab'])->content('Boom'))->options(new GitlabOptions()->milestone('J')),
            [
                'id' => '456',
                'title' => 'Foobar',
                'description' => 'Boom',
                'milestone' => 'J',
            ],
        ];
    }

    #[DataProvider('projectPathProvider')]
    public function testSendEncodesProjectPath(string $projectId, string $expectedUrl)
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($expectedUrl) {
            $this->assertSame($expectedUrl, $url);

            return new MockResponse('{"id":84}', ['http_code' => 201]);
        });

        $this->assertSame('84', $this->createTransport($client, $projectId)->send(new ChatMessage('Qux'))->getMessageId());
        $this->assertSame('84', $this->createTransport($client)->send(new ChatMessage('Qux', new GitlabOptions()->projectId($projectId)))->getMessageId());
    }

    public static function projectPathProvider(): iterable
    {
        yield ['123', 'https://gitlab.com/api/v4/projects/123/issues'];
        yield ['acme/e-commerce', 'https://gitlab.com/api/v4/projects/acme%2Fe-commerce/issues'];
        yield ['_legacy__group/sub.group/app_', 'https://gitlab.com/api/v4/projects/_legacy__group%2Fsub.group%2Fapp_/issues'];
        yield ['a/../../b', 'https://gitlab.com/api/v4/projects/a%2F..%2F..%2Fb/issues'];
    }

    #[DataProvider('errorProvider')]
    public function testSendWithErrorResponseThrowsTransportException(int $statusCode, string $errorMessage, string $body = '[]')
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode]));
        $transport = $this->createTransport($client, 0);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send(new ChatMessage('Qux'));
    }

    public static function errorProvider(): iterable
    {
        yield [400, 'Unable to create the GitLab issue (status code: 400).'];
        yield [400, 'Unable to create the GitLab issue (status code: 400): "title is missing".', '{"error":"title is missing"}'];
        yield [400, 'Unable to create the GitLab issue (status code: 400). Invalid fields: "title" (errors: "Foo", "Bar"), "milestone" (errors: "Baz").', '{"message":{"title":["Foo","Bar"],"milestone":["Baz"]}}'];
        yield [404, 'Unable to create the GitLab issue (status code: 404): "404 Project Not Found".', '{"message":"404 Project Not Found"}'];
        yield [422, 'Unable to create the GitLab issue (status code: 422): "Foo".', '{"message":"Foo"}'];
        yield [422, 'Unable to create the GitLab issue (status code: 422). Invalid fields: "base" (errors: "Spam detected").', '{"message":{"base":"Spam detected"}}'];
        yield [502, 'Unable to create the GitLab issue (status code: 502).', '<html>Bad Gateway</html>'];
        yield [201, 'Unable to create the GitLab issue: the response contains no issue ID.', '{"iid":14}'];
        yield [201, 'Unable to create the GitLab issue: the response contains no issue ID.', 'not json'];
    }

    #[DataProvider('unreachableServerProvider')]
    public function testSendWithUnreachableServerThrowsTransportException(MockResponse $response)
    {
        $client = new MockHttpClient($response);
        $transport = $this->createTransport($client, '0');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs('Could not reach the remote GitLab server.');

        $transport->send(new ChatMessage('Qux'));
    }

    public static function unreachableServerProvider(): iterable
    {
        yield [new MockResponse('', ['error' => 'Connection refused'])];
        yield [new MockResponse(['{"id":', new HttpClientTransportException('Connection reset')], ['http_code' => 201])];
    }

    public function testSendWithForeignOptionsThrows()
    {
        $transport = $this->createTransport(new MockHttpClient(), '0');

        $this->expectException(UnsupportedOptionsException::class);

        $transport->send(new ChatMessage('Qux', new TestOptions(['icon_emoji' => ':fire:'])));
    }

    #[DataProvider('invalidMessageProvider')]
    public function testSendThrows(string $errorMessage, array $defaults, ChatMessage $message)
    {
        $transport = $this->createTransport(new MockHttpClient(), $defaults['project_id']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send($message);
    }

    public static function invalidMessageProvider(): iterable
    {
        $errorMessage = \sprintf('The "%s" transport requires either the DSN "project_id" query parameter or the "%s" message options "projectId".', GitlabTransport::class, GitlabOptions::class);
        yield [$errorMessage, ['project_id' => null], new ChatMessage('Baz')];
        yield [$errorMessage, ['project_id' => null], new ChatMessage('Baz', new GitlabOptions())];
        yield [$errorMessage, ['project_id' => null], new ChatMessage('Baz', new GitlabOptions()->projectId(''))];
        yield [$errorMessage, ['project_id' => null], ChatMessage::fromNotification(new Notification('Foobar'))];

        $errorMessage = \sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "title" to be a non-empty string.', GitlabTransport::class, ChatMessage::class, GitlabOptions::class);
        yield [$errorMessage, ['project_id' => '0'], new ChatMessage('')];
        yield [$errorMessage, ['project_id' => '0'], new ChatMessage('', new GitlabOptions())];
        yield [$errorMessage, ['project_id' => '0'], new ChatMessage('', new GitlabOptions()->title(''))];
        yield [$errorMessage, ['project_id' => '0'], ChatMessage::fromNotification(new Notification())];
    }
}
