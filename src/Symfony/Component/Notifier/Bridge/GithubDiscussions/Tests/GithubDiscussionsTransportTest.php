<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GithubDiscussions\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Notifier\Bridge\GithubDiscussions\GithubDiscussionsOptions;
use Symfony\Component\Notifier\Bridge\GithubDiscussions\GithubDiscussionsTransport;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\DesktopMessage;
use Symfony\Component\Notifier\Message\EmailMessage;
use Symfony\Component\Notifier\Message\NullMessage;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author https://github.com/kevinonthebit
 */
final class GithubDiscussionsTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null, ?string $repositoryId = null, ?string $categoryId = null, ?string $host = null): GithubDiscussionsTransport
    {
        return new GithubDiscussionsTransport('access_token', $repositoryId, $categoryId, $client ?? new MockHttpClient())->setHost($host);
    }

    public static function toStringProvider(): iterable
    {
        yield [
            'github-discussions://api.github.com/graphql',
            self::createTransport(),
        ];

        yield [
            'github-discussions://api.custom.ghe.com/graphql?repositoryId=MDEwOlJlcG9zaXRvcnk0NTgwNTg%3D&categoryId=DIC_kwDOAAb9Ss4B-jSg',
            self::createTransport(null, 'MDEwOlJlcG9zaXRvcnk0NTgwNTg=', 'DIC_kwDOAAb9Ss4B-jSg', 'api.custom.ghe.com'),
        ];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Foo')];
        yield [new ChatMessage('Foo', new GithubDiscussionsOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new DesktopMessage('Foo', 'Bar')];
        yield [new DummyMessage()];
        yield [new EmailMessage(new RawMessage('Foo'))];
        yield [new NullMessage(new DummyMessage())];
        yield [new PushMessage('Foo', 'Bar')];
        yield [new SmsMessage('Foo', 'Bar')];
    }

    #[DataProvider('messageProvider')]
    public function testSend(ChatMessage $message, string $expectedQuery)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedQuery) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.github.com/graphql', $url);

            $headers = $options['headers'];
            $this->assertContains('Authorization: Bearer access_token', $headers);
            $this->assertContains('Accept: application/json', $headers);
            $this->assertContains('Content-Type: application/json', $headers);

            $actualBody = json_decode($options['body'], true);
            $this->assertSame($expectedQuery, $actualBody['query']);

            return new MockResponse('{"data":{"createDiscussion":{"discussion":{"id":"1"}}}}');
        });

        $transport = $this->createTransport($client, 'Foo', 'Bar');
        $sentMessage = $transport->send($message);

        $this->assertSame('1', $sentMessage->getMessageId());
    }

    public static function messageProvider(): iterable
    {
        yield 'Message options: all.' => [
            new ChatMessage('F', new GithubDiscussionsOptions()
                ->setRepositoryId('A')
                ->setCategoryId('B')
                ->setTitle('C')
                ->setBody('D')
                ->setClientMutationId('E'),
            ),
            'mutation { createDiscussion(input: { repositoryId: "A", categoryId: "B", title: "C", body: "D", clientMutationId: "E" }) { discussion { id } } }',
        ];

        yield 'Message options: all non-empty strings with 0.' => [
            new ChatMessage('F', new GithubDiscussionsOptions()
                ->setRepositoryId('0')
                ->setCategoryId('0')
                ->setTitle('0')
                ->setBody('0'),
            ),
            'mutation { createDiscussion(input: { repositoryId: "0", categoryId: "0", title: "0", body: "0", clientMutationId: "" }) { discussion { id } } }',
        ];

        yield 'Message: title. Message options: repository id, category id, and body.' => [
            new ChatMessage('F', new GithubDiscussionsOptions()
                ->setRepositoryId('A')
                ->setCategoryId('B')
                ->setBody('D')
            ),
            'mutation { createDiscussion(input: { repositoryId: "A", categoryId: "B", title: "F", body: "D", clientMutationId: "" }) { discussion { id } } }',
        ];

        yield 'DSN query parameters: repository id and category id. Message: title. Message options: body.' => [
            new ChatMessage('F', new GithubDiscussionsOptions()->setBody('D')),
            'mutation { createDiscussion(input: { repositoryId: "Foo", categoryId: "Bar", title: "F", body: "D", clientMutationId: "" }) { discussion { id } } }',
        ];

        yield 'DSN query parameters: repository id and category id. Notification: title and body.' => [
            ChatMessage::fromNotification(new Notification('G', ['chat/github-discussions'])->content('H')),
            'mutation { createDiscussion(input: { repositoryId: "Foo", categoryId: "Bar", title: "G", body: "H" }) { discussion { id } } }',
        ];

        yield 'DSN query parameters: repository id and category id. Notification: title and body. Message options: client mutation id.' => [
            ChatMessage::fromNotification(new Notification('G', ['chat/github'])
                ->content('H'))
                ->options(new GithubDiscussionsOptions()->setClientMutationId('E')),
            'mutation { createDiscussion(input: { repositoryId: "Foo", categoryId: "Bar", title: "G", body: "H", clientMutationId: "E" }) { discussion { id } } }',
        ];
    }

    #[DataProvider('errorProvider')]
    public function testSendWithErrorResponseThrowsTransportException(int $statusCode, ?bool $hasErrors = false)
    {
        $body = ['message' => 'Boom'];
        if ($hasErrors) {
            $body['errors'] = $body;
        }

        $client = new MockHttpClient(new MockResponse(json_encode($body), ['http_code' => $statusCode]));
        $transport = $this->createTransport($client);

        $expectedMessage = $hasErrors
            ? 'Unable to create the GitHub discussion: "Boom".'
            : "Unable to create the GitHub discussion (status code: {$statusCode}): \"Boom\".";

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageIs($expectedMessage);

        $options = new GithubDiscussionsOptions()->setRepositoryId('Foo')->setCategoryId('Bar')->setBody('Baz');
        $transport->send(new ChatMessage('Qux', $options));
    }

    public static function errorProvider(): iterable
    {
        yield [200, true];
        yield [400];
    }

    #[DataProvider('invalidMessageProvider')]
    public function testSendThrows(string $errorMessage, array $defaults, ChatMessage $message)
    {
        $transport = $this->createTransport(new MockHttpClient(), $defaults['repositoryId'], $defaults['categoryId']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageIs($errorMessage);

        $transport->send($message);
    }

    public static function invalidMessageProvider(): iterable
    {
        // No repository id.
        $errorMessage = \sprintf('The "%s" transport requires either the DSN "repositoryId" query parameter or the "%s" message options "repositoryId".', GithubDiscussionsTransport::class, GithubDiscussionsOptions::class);
        yield [$errorMessage, ['repositoryId' => null, 'categoryId' => null], new ChatMessage('F')];
        yield [$errorMessage, ['repositoryId' => null, 'categoryId' => null], new ChatMessage('F', new GithubDiscussionsOptions())];
        yield [$errorMessage, ['repositoryId' => null, 'categoryId' => null], new ChatMessage('F', new GithubDiscussionsOptions()->setRepositoryId(''))];
        yield [$errorMessage, ['repositoryId' => null, 'categoryId' => null], ChatMessage::fromNotification(new Notification())];

        // No category id.
        $errorMessage = \sprintf('The "%s" transport requires either the DNS "categoryId" query parameter or the "%s" message option "categoryId".', GithubDiscussionsTransport::class, GithubDiscussionsOptions::class);
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => null], new ChatMessage('F')];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => null], new ChatMessage('F', new GithubDiscussionsOptions())];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => null], new ChatMessage('F', new GithubDiscussionsOptions()->setCategoryId(''))];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => null], ChatMessage::fromNotification(new Notification())];

        // No title.
        $errorMessage = \sprintf('The "%s" transport requires either the "%s" message "subject" or the "%s" message options "title" to be a non-empty string.', GithubDiscussionsTransport::class, ChatMessage::class, GithubDiscussionsOptions::class);
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => 'B'], new ChatMessage('')];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => 'B'], new ChatMessage('', new GithubDiscussionsOptions())];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => 'B'], new ChatMessage('', new GithubDiscussionsOptions()->setTitle(''))];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => 'B'], ChatMessage::fromNotification(new Notification())];

        // No body.
        $errorMessage = \sprintf('The "%s" transport requires either the "%s" message notification "content" or the "%s" message options "body" to be a non-empty string.', GithubDiscussionsTransport::class, ChatMessage::class, GithubDiscussionsOptions::class);
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => 'B'], new ChatMessage('F')];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => 'B'], new ChatMessage('F', new GithubDiscussionsOptions())];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => 'B'], new ChatMessage('F', new GithubDiscussionsOptions()->setBody(''))];
        yield [$errorMessage, ['repositoryId' => 'A', 'categoryId' => 'B'], ChatMessage::fromNotification(new Notification('F'))];
    }
}
