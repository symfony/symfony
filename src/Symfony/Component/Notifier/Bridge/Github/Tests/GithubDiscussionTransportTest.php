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
use Symfony\Component\HttpClient\Exception\TransportException as HttpClientTransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Github\GithubDiscussionOptions;
use Symfony\Component\Notifier\Bridge\Github\GithubDiscussionTransport;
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
final class GithubDiscussionTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?string $repositoryId = null, ?string $categoryId = null, ?string $host = null): GithubDiscussionTransport
    {
        return new GithubDiscussionTransport('access_token', $repositoryId, $categoryId, $client ?? new MockHttpClient())->setHost($host);
    }

    public static function toStringProvider(): iterable
    {
        yield [
            'github+discussion://api.github.com/graphql',
            self::createTransport(),
        ];

        yield [
            'github+discussion://api.custom.ghe.com/graphql?repository_id=MDEwOlJlcG9zaXRvcnk0NTgwNTg%3D&category_id=DIC_kwDOAAb9Ss4B-jSg',
            self::createTransport(null, 'MDEwOlJlcG9zaXRvcnk0NTgwNTg=', 'DIC_kwDOAAb9Ss4B-jSg', 'api.custom.ghe.com'),
        ];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Foo')];
        yield [new ChatMessage('Foo', new GithubDiscussionOptions())];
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
    public function testSend(ChatMessage $message, array $expectedInput)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedInput) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.github.com/graphql', $url);

            $headers = $options['headers'];
            $this->assertContains('Authorization: Bearer access_token', $headers);
            $this->assertContains('Accept: application/json', $headers);
            $this->assertContains('Content-Type: application/json', $headers);

            $expectedBody = [
                'query' => 'mutation($input: CreateDiscussionInput!) { createDiscussion(input: $input) { discussion { id } } }',
                'variables' => [
                    'input' => $expectedInput,
                ],
            ];

            $actualBody = json_decode($options['body'], true);
            $this->assertSame($expectedBody, $actualBody);

            return new MockResponse('{"data":{"createDiscussion":{"discussion":{"id":"1"}}}}');
        });

        $transport = $this->createTransport($client, 'Foo', 'Bar');
        $sentMessage = $transport->send($message);

        $this->assertSame('1', $sentMessage->getMessageId());
    }

    public static function messageProvider(): iterable
    {
        yield 'Message options: all.' => [
            new ChatMessage('F', new GithubDiscussionOptions()
                ->repositoryId('A')
                ->categoryId('B')
                ->title('C')
                ->body('D')
                ->clientMutationId('E'),
            ),
            [
                'repositoryId' => 'A',
                'categoryId' => 'B',
                'title' => 'C',
                'body' => 'D',
                'clientMutationId' => 'E',
            ],
        ];

        yield 'Message options: all non-empty strings with 0.' => [
            new ChatMessage('F', new GithubDiscussionOptions()
                ->repositoryId('0')
                ->categoryId('0')
                ->title('0')
                ->body('0'),
            ),
            [
                'repositoryId' => '0',
                'categoryId' => '0',
                'title' => '0',
                'body' => '0',
            ],
        ];

        yield 'Message: title. Message options: repository id, category id, and body.' => [
            new ChatMessage('F', new GithubDiscussionOptions()
                ->repositoryId('A')
                ->categoryId('B')
                ->body('D')
            ),
            [
                'repositoryId' => 'A',
                'categoryId' => 'B',
                'title' => 'F',
                'body' => 'D',
            ],
        ];

        yield 'DSN query parameters: repository id and category id. Message: title. Message options: body.' => [
            new ChatMessage('F', new GithubDiscussionOptions()->body('D')),
            [
                'repositoryId' => 'Foo',
                'categoryId' => 'Bar',
                'title' => 'F',
                'body' => 'D',
            ],
        ];

        yield 'DSN query parameters: repository id and category id. Notification: title and body.' => [
            ChatMessage::fromNotification(new Notification('G', ['chat/github'])->content('H')),
            [
                'repositoryId' => 'Foo',
                'categoryId' => 'Bar',
                'title' => 'G',
                'body' => 'H',
            ],
        ];

        yield 'DSN query parameters: repository id and category id. Notification: title and body. Message options: client mutation id.' => [
            ChatMessage::fromNotification(new Notification('G', ['chat/github'])
                ->content('H'))
                ->options(new GithubDiscussionOptions()->clientMutationId('E')),
            [
                'repositoryId' => 'Foo',
                'categoryId' => 'Bar',
                'title' => 'G',
                'body' => 'H',
                'clientMutationId' => 'E',
            ],
        ];

        yield 'DSN query parameters: repository id and category id. Notification: title and body. Message options: empty strings.' => [
            ChatMessage::fromNotification(new Notification('G', ['chat/github'])->content('H'))
                ->options(new GithubDiscussionOptions()->repositoryId('')->categoryId('')->title('')->body('')),
            [
                'repositoryId' => 'Foo',
                'categoryId' => 'Bar',
                'title' => 'G',
                'body' => 'H',
            ],
        ];
    }

    #[DataProvider('errorProvider')]
    public function testSendWithErrorResponseThrowsTransportException(int $statusCode, string $errorMessage, string $body)
    {
        $client = new MockHttpClient(new MockResponse($body, ['http_code' => $statusCode]));
        $transport = $this->createTransport($client);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $options = new GithubDiscussionOptions()->repositoryId('Foo')->categoryId('Bar')->body('Baz');
        $transport->send(new ChatMessage('Qux', $options));
    }

    public static function errorProvider(): iterable
    {
        yield [200, 'Unable to create the GitHub discussion: "Boom".', '{"errors":[{"message":"Boom"}]}'];
        yield [200, 'Unable to create the GitHub discussion: the response contains no discussion id.', '{}'];
        yield [400, 'Unable to create the GitHub discussion (status code: 400): "Boom".', '{"message":"Boom"}'];
        yield [403, 'Unable to create the GitHub discussion (status code: 403): "Boom".', '{"message":"Boom"}'];
    }

    public function testSendWithUnreachableServerThrowsTransportException()
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Connection refused']));
        $transport = $this->createTransport($client, 'Foo', 'Bar');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs('Could not reach the remote GitHub server.');

        $transport->send(new ChatMessage('Qux', new GithubDiscussionOptions()->body('Baz')));
    }

    public function testSendWithUnreadableBodyThrowsTransportException()
    {
        $client = new MockHttpClient(new MockResponse(['{"data":', new HttpClientTransportException('Connection reset')], ['http_code' => 200]));
        $transport = $this->createTransport($client, 'Foo', 'Bar');

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs('Could not reach the remote GitHub server.');

        $transport->send(new ChatMessage('Qux', new GithubDiscussionOptions()->body('Baz')));
    }

    public function testSendWithForeignOptionsThrows()
    {
        $transport = $this->createTransport(new MockHttpClient());

        $this->expectException(UnsupportedOptionsException::class);
        $this->expectExceptionMessageIsOrContains(GithubDiscussionOptions::class);

        $transport->send(new ChatMessage('F', new TestOptions(['icon_emoji' => ':fire:'])));
    }

    #[DataProvider('invalidMessageProvider')]
    public function testSendThrows(string $errorMessage, array $defaults, ChatMessage $message)
    {
        $transport = $this->createTransport(new MockHttpClient(), $defaults['repository_id'], $defaults['category_id']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send($message);
    }

    public static function invalidMessageProvider(): iterable
    {
        $errorMessage = \sprintf('The "%s" transport requires either the DSN "repository_id" query parameter or the "%s" message options "repositoryId".', GithubDiscussionTransport::class, GithubDiscussionOptions::class);
        yield [$errorMessage, ['repository_id' => null, 'category_id' => null], new ChatMessage('F')];
        yield [$errorMessage, ['repository_id' => null, 'category_id' => null], new ChatMessage('F', new GithubDiscussionOptions())];
        yield [$errorMessage, ['repository_id' => null, 'category_id' => null], new ChatMessage('F', new GithubDiscussionOptions()->repositoryId(''))];
        yield [$errorMessage, ['repository_id' => null, 'category_id' => null], ChatMessage::fromNotification(new Notification())];

        $errorMessage = \sprintf('The "%s" transport requires either the DSN "category_id" query parameter or the "%s" message options "categoryId".', GithubDiscussionTransport::class, GithubDiscussionOptions::class);
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => null], new ChatMessage('F')];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => null], new ChatMessage('F', new GithubDiscussionOptions())];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => null], new ChatMessage('F', new GithubDiscussionOptions()->categoryId(''))];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => null], ChatMessage::fromNotification(new Notification())];

        $errorMessage = \sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "title" to be a non-empty string.', GithubDiscussionTransport::class, ChatMessage::class, GithubDiscussionOptions::class);
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => 'B'], new ChatMessage('')];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => 'B'], new ChatMessage('', new GithubDiscussionOptions())];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => 'B'], new ChatMessage('', new GithubDiscussionOptions()->title(''))];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => 'B'], ChatMessage::fromNotification(new Notification())];

        $errorMessage = \sprintf('The "%s" transport requires either the "%s" message notification "content" or the "%s" message options "body" to be a non-empty string.', GithubDiscussionTransport::class, ChatMessage::class, GithubDiscussionOptions::class);
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => 'B'], new ChatMessage('F')];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => 'B'], new ChatMessage('F', new GithubDiscussionOptions())];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => 'B'], new ChatMessage('F', new GithubDiscussionOptions()->body(''))];
        yield [$errorMessage, ['repository_id' => 'A', 'category_id' => 'B'], ChatMessage::fromNotification(new Notification('F'))];
    }
}
