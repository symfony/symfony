<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Firebase\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Firebase\FirebaseOptions;
use Symfony\Component\Notifier\Bridge\Firebase\FirebaseTransport;
use Symfony\Component\Notifier\Bridge\Firebase\TargetType;
use Symfony\Component\Notifier\Exception\InvalidArgumentException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnregisteredRecipientException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 * @author Vojtech Smejkal <https://vojtechsmejkal.cz>
 */
final class FirebaseTransportTest extends TransportTestCase
{
    private const PRIVATE_KEY = "-----BEGIN PRIVATE KEY-----\nMIIBVAIBADANBgkqhkiG9w0BAQEFAASCAT4wggE6AgEAAkEAmU2f/GKCLuvw8NAl\nbqJW5RxhMrUrcampGQxz2F2OT3fqoyKBhAGzNhxbgPZYDeXp7WNNLTk9WLT7sDNM\ndjVUuQIDAQABAkAtOTX52QF4YAfKskxoj6E8oxuVPtabCCanCgJekHK7xDpYpYre\ncvxoPhw0c4McZiFoBOlr0TqyY9qpDWXDHLDFAiEAy9jNU/N438WrurUPuOfyqIYx\n25NJWQ7sgjfDJBMVHO8CIQDAhmed4Uih7QKZAMPeRayFeemdjcXNmN4wp/YjiLZ4\n1wIgaTWnnBnAnDYo0T+cMsI8QvCoEP0u0TFbrkXbiOX0cq8CIQCrg9GxrG75mt1y\nk2TrkuS0cLy4GQJ8PFDNxgSY+YWeNwIgavjv+v6MgyLrMTuZsAd67+5Z5axjdJL8\nbwLzq+QOXk8=\n-----END PRIVATE KEY-----\n";

    public static function createTransport(?HttpClientInterface $client = null): FirebaseTransport
    {
        return new FirebaseTransport('', 'test_project_id', 'firebase-adminsdk-test@test-project.iam.gserviceaccount.com', 'private_key_id', self::PRIVATE_KEY, $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['firebase://fcm.googleapis.com', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new DummyMessage()];
    }

    #[DataProvider('targetTypeProvider')]
    public function testSendUsesTargetTypeAsMessageKey(TargetType $targetType, string $target)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($targetType, $target): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://fcm.googleapis.com/v1/projects/test_project_id/messages:send', $url);

            $message = json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR)['message'];

            $this->assertSame($target, $message[$targetType->value]);
            foreach (TargetType::cases() as $otherTargetType) {
                if ($otherTargetType !== $targetType) {
                    $this->assertArrayNotHasKey($otherTargetType->value, $message);
                }
            }
            $this->assertSame('Hello!', $message['notification']['body']);

            return new MockResponse(json_encode(['name' => 'projects/test_project_id/messages/0:1500415314455276%31bd1c9631bd1c96']), ['response_headers' => ['content-type' => ['application/json']], 'http_code' => 200]);
        });

        $sentMessage = self::createTransport($client)->send(new ChatMessage('Hello!', new FirebaseOptions($target, [], [], $targetType)));

        $this->assertSame('projects/test_project_id/messages/0:1500415314455276%31bd1c9631bd1c96', $sentMessage->getMessageId());
    }

    public static function targetTypeProvider(): iterable
    {
        yield 'topic' => [TargetType::Topic, 'news'];
        yield 'token' => [TargetType::Token, 'registration-token'];
        yield 'fid' => [TargetType::Fid, 'installation-id'];
        yield 'condition' => [TargetType::Condition, "'news' in topics"];
    }

    public function testSendWithoutTargetThrows()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires the "token", "fid", "topic" or "condition" option to be set');

        self::createTransport()->send(new ChatMessage('Hello!'));
    }

    #[DataProvider('sendWithErrorThrowsExceptionProvider')]
    public function testSendWithErrorThrowsTransportException(ResponseInterface $response)
    {
        $this->expectException(TransportException::class);

        $client = new MockHttpClient(static fn (): ResponseInterface => $response);
        $options = new class('recipient-id', []) extends FirebaseOptions {};

        $transport = self::createTransport($client);

        $transport->send(new ChatMessage('Hello!', $options));
    }

    public function testSendWithOtherErrorKeepsTheRecipient()
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'error' => [
                'code' => 400,
                'message' => 'The registration token is not a valid FCM registration token',
                'status' => 'INVALID_ARGUMENT',
                'details' => [
                    ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'INVALID_ARGUMENT'],
                    ['@type' => 'type.googleapis.com/google.rpc.BadRequest', 'fieldViolations' => [['field' => 'message.token']]],
                ],
            ],
        ], ['http_code' => 400]));

        try {
            self::createTransport($client)->send(new ChatMessage('Hello!', new FirebaseOptions('registration-token', [], [], TargetType::Token)));
            $this->fail('The message should not have been sent.');
        } catch (TransportException $e) {
            $this->assertNotInstanceOf(UnregisteredRecipientException::class, $e);
        }
    }

    public function testSendToUnregisteredRecipient()
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'error' => [
                'code' => 404,
                'message' => 'Requested entity was not found.',
                'status' => 'NOT_FOUND',
                'details' => [
                    ['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED'],
                ],
            ],
        ], ['http_code' => 404]));

        $this->expectException(UnregisteredRecipientException::class);
        $this->expectExceptionMessage('Firebase server responded with error "Requested entity was not found."');

        self::createTransport($client)->send(new ChatMessage('Hello!', new FirebaseOptions('registration-token', [], [], TargetType::Token)));
    }

    #[DataProvider('notificationBodyProvider')]
    public function testSendSetsTheNotificationBody(string $expectedBody, FirebaseOptions $options)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedBody): ResponseInterface {
            $this->assertSame($expectedBody, json_decode($options['body'], true)['message']['notification']['body']);

            return new MockResponse('{"name":"projects/test_project_id/messages/1"}', ['response_headers' => ['content-type' => ['application/json']]]);
        });

        self::createTransport($client)->send(new ChatMessage('Hello!', $options));
    }

    public static function notificationBodyProvider(): iterable
    {
        yield 'subject' => ['Hello!', new FirebaseOptions('recipient-id')];
        yield 'body option' => ['body option', (new FirebaseOptions('recipient-id'))->body('body option')];
    }

    public function testSendOmitsEmptyData()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertObjectNotHasProperty('data', json_decode($options['body'])->message);

            return new MockResponse('{"name":"projects/test_project_id/messages/1"}', ['response_headers' => ['content-type' => ['application/json']]]);
        });

        self::createTransport($client)->send(new ChatMessage('Hello!', new FirebaseOptions('recipient-id')));
    }

    #[DataProvider('messageDataProvider')]
    public function testSendKeepsData(array $data)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($data): ResponseInterface {
            $this->assertEquals((object) $data, json_decode($options['body'])->message->data);

            return new MockResponse('{"name":"projects/test_project_id/messages/1"}', ['response_headers' => ['content-type' => ['application/json']]]);
        });

        self::createTransport($client)->send(new ChatMessage('Hello!', new FirebaseOptions('recipient-id', [], $data)));
    }

    public static function messageDataProvider(): iterable
    {
        yield 'string keys' => [['key' => 'value']];
        yield 'integer-like keys' => [['0' => 'zero', '1' => 'one']];
    }

    public static function sendWithErrorThrowsExceptionProvider(): iterable
    {
        yield [new MockResponse(
            json_encode(['error' => ['message' => 'testErrorCode']]),
            ['response_headers' => ['content-type' => ['application/json']], 'http_code' => 200]
        )];

        yield [new MockResponse(
            json_encode(['error' => ['message' => 'testErrorCode']]),
            ['response_headers' => ['content-type' => ['application/json']], 'http_code' => 400]
        )];
    }
}
