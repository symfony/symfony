<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Github\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Github\GithubIssueOptions;
use Symfony\Component\Notifier\Bridge\Github\GithubIssueTransport;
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
final class GithubIssueTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?string $apiVersion = null, ?string $repository = null, ?string $host = null): GithubIssueTransport
    {
        return new GithubIssueTransport('access_token', $apiVersion, $repository, $client ?? new MockHttpClient())->setHost($host);
    }

    public static function toStringProvider(): iterable
    {
        yield [
            'github://api.github.com',
            self::createTransport(),
        ];

        yield [
            'github://new.github.com?api_version=2026-03-10&repository=foo%2Fbar',
            self::createTransport(null, '2026-03-10', 'foo/bar', 'new.github.com'),
        ];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Foo')];
        yield [new ChatMessage('Foo', new GithubIssueOptions())];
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
            $this->assertSame("https://api.github.com/repos/{$expected['repository']}/issues", $url);

            $headers = $options['headers'];
            $this->assertContains('Authorization: Bearer access_token', $headers);
            $this->assertContains('Accept: application/vnd.github.raw+json', $headers);
            $this->assertContains('Content-Type: application/json', $headers);
            $this->assertContains('X-GitHub-Api-Version: 2026-03-10', $headers);

            $actualBody = json_decode($options['body'], true);
            $this->assertSame($expected['title'], $actualBody['title']);

            $keys = ['body', 'status', 'milestone', 'labels', 'assignees', 'issue_field_values', 'type', 'parent_issue_id'];
            foreach ($keys as $key) {
                \array_key_exists($key, $expected)
                    ? $this->assertSame($expected[$key], $actualBody[$key])
                    : $this->assertArrayNotHasKey($key, $actualBody);
            }

            return new MockResponse('{"id":"1"}');
        });

        $transport = $this->createTransport($client, '2026-03-10', 'bar/foo');
        $sentMessage = $transport->send($message);

        $this->assertSame('1', $sentMessage->getMessageId());
    }

    public static function messageProvider(): iterable
    {
        yield 'Message options: all.' => [
            new ChatMessage('Baz', new GithubIssueOptions()
                ->repository('foo/bar')
                ->title('Foo')
                ->body('Bar')
                ->status('A')
                ->milestone('B')
                ->labels(['C'])
                ->assignees(['D'])
                ->issueFieldValues([['field_id' => 1, 'value' => 'E']])
                ->type('F')
                ->parentIssueId(2),
            ),
            [
                'repository' => 'foo/bar',
                'title' => 'Foo',
                'body' => 'Bar',
                'status' => 'A',
                'milestone' => 'B',
                'labels' => ['C'],
                'assignees' => ['D'],
                'issue_field_values' => [['field_id' => 1, 'value' => 'E']],
                'type' => 'F',
                'parent_issue_id' => 2,
            ],
        ];

        yield 'Message options: title as an integer and repository.' => [
            new ChatMessage('Baz', new GithubIssueOptions()
                ->repository('foo/bar')
                ->title(0)
            ),
            [
                'repository' => 'foo/bar',
                'title' => '0'
            ],
        ];

        yield 'Message: title. Message options: repository.' => [
            new ChatMessage('Baz', new GithubIssueOptions()->repository('foo/bar')),
            [
                'repository' => 'foo/bar',
                'title' => 'Baz',
            ],
        ];

        yield 'DSN query parameters: repository. Message: title. Message options: empty.' => [
            new ChatMessage('Baz', new GithubIssueOptions()),
            [
                'repository' => 'bar/foo',
                'title' => 'Baz',
            ],
        ];

        yield 'DSN query parameters: repository. Message: title. Message options: none.' => [
            new ChatMessage('Baz'),
            [
                'repository' => 'bar/foo',
                'title' => 'Baz',
            ],
        ];

        yield 'DSN query parameters: repository. Notification: title and body.' => [
            ChatMessage::fromNotification(new Notification('Foobar', ['chat/github'])->content('Boom')),
            [
                'repository' => 'bar/foo',
                'title' => 'Foobar',
                'body' => 'Boom',
            ],
        ];

        yield 'DSN query parameters: repository. Notification: title and body. Message options: labels.' => [
            ChatMessage::fromNotification(new Notification('Foobar', ['chat/github'])->content('Boom'))->options(new GithubIssueOptions()->labels(['C'])),
            [
                'repository' => 'bar/foo',
                'title' => 'Foobar',
                'body' => 'Boom',
                'labels' => ['C'],
            ],
        ];
    }

    #[DataProvider('errorProvider')]
    public function testSendWithErrorResponseThrowsTransportException(int $statusCode, ?array $errors = [])
    {
        $body = ['message' => 'Foo'];
        if ($errors) {
            $body['errors'] = $errors;
        }

        $client = new MockHttpClient(new MockResponse(json_encode($body), ['http_code' => $statusCode]));
        $transport = $this->createTransport($client);

        $relatedFields = array_map(static fn ($error) => "\"{$error['field']}\" (error code: {$error['code']})", $errors);
        $expectedMessage = $errors
            ? "Unable to create the GitHub issue (status code: {$statusCode}): Foo. Related fields: ".implode(', ', $relatedFields).'.'
            : "Unable to create the GitHub issue (status code: {$statusCode}): Foo.";

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs($expectedMessage);

        $options = new GithubIssueOptions()->repository('foo/bar');
        $transport->send(new ChatMessage('Baz', $options));
    }

    public static function errorProvider(): iterable
    {
        yield 'Bad Request.' => [400];
        yield 'Unauthorized.' => [401];
        yield 'Forbidden.' => [403];
        yield 'Resource not found.' => [404];
        yield 'Issues are disabled in the repository.' => [410];
        yield 'Validation failed, or the endpoint has been spammed.' => [422];
        yield 'Validation failed with multiple errors.' => [422, [['value' => 1, 'resource' => 'Issue', 'field' => 'type', 'code' => 'invalid']]];
        yield 'Service unavailable.' => [503];
    }

    #[DataProvider('invalidRepositoryProvider')]
    public function testSendWithInvalidRepositoryFromDsnQueryParametersThrows(string $repository)
    {
        $transport = $this->createTransport(new MockHttpClient(), null, $repository);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(\sprintf('The GitHub repository must be in the "owner/name" format, "%s" given.', $repository));

        $transport->send(new ChatMessage('Baz'));
    }

    #[DataProvider('invalidRepositoryProvider')]
    public function testSendWithInvalidRepositoryFromMessageOptionsThrows(string $repository)
    {
        $transport = $this->createTransport(new MockHttpClient());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs(\sprintf('The GitHub repository must be in the "owner/name" format, "%s" given.', $repository));

        $transport->send(new ChatMessage('Baz', new GithubIssueOptions()->repository($repository)));
    }

    public static function invalidRepositoryProvider(): iterable
    {
        yield ['foo'];
        yield ['foo/bar/baz'];
        yield ['foo/../../user'];
        yield ['../foo'];
        yield ['foo/..'];
        yield ['foo bar/baz'];
    }

    public function testSendWithForeignOptionsThrows()
    {
        $transport = $this->createTransport(new MockHttpClient());

        $this->expectException(UnsupportedOptionsException::class);
        $this->expectExceptionMessageIsOrContains(GithubIssueOptions::class);

        $transport->send(new ChatMessage('Baz', new TestOptions(['icon_emoji' => ':fire:'])));
    }

    #[DataProvider('invalidMessageProvider')]
    public function testSendThrows(string $errorMessage, array $defaults, ChatMessage $message)
    {
        $transport = $this->createTransport(new MockHttpClient(), null, $defaults['repository']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send($message);
    }

    public static function invalidMessageProvider(): iterable
    {
        // No repository.
        $errorMessage = \sprintf('The "%s" transport requires either the DSN "repository" query parameter or the "%s" message options "repository".', GithubIssueTransport::class, GithubIssueOptions::class);
        yield [$errorMessage, ['repository' => null], new ChatMessage('Baz')];
        yield [$errorMessage, ['repository' => null], new ChatMessage('Baz', new GithubIssueOptions())];
        yield [$errorMessage, ['repository' => null], new ChatMessage('Baz', new GithubIssueOptions()->repository(''))];
        yield [$errorMessage, ['repository' => null], ChatMessage::fromNotification(new Notification('Foobar'))];

        // No title.
        $errorMessage = \sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "title" to be a non-empty string.', GithubIssueTransport::class, ChatMessage::class, GithubIssueOptions::class);
        yield [$errorMessage, ['repository' => 'foo/bar'], new ChatMessage('')];
        yield [$errorMessage, ['repository' => 'foo/bar'], new ChatMessage('', new GithubIssueOptions())];
        yield [$errorMessage, ['repository' => 'foo/bar'], new ChatMessage('', new GithubIssueOptions()->title(''))];
        yield [$errorMessage, ['repository' => 'foo/bar'], ChatMessage::fromNotification(new Notification())];
    }
}
