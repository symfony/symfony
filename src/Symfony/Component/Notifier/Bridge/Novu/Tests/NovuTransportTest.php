<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Novu\Tests;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Novu\NovuOptions;
use Symfony\Component\Notifier\Bridge\Novu\NovuTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Component\Notifier\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class NovuTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): TransportInterface
    {
        return (new NovuTransport('9c9ced75881ddc65c033273f466b42d1', $client ?? new MockHttpClient()))->setHost('host.test');
    }

    public static function toStringProvider(): iterable
    {
        yield ['novu://host.test', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new PushMessage('test', '{}', new NovuOptions(123, null, null, 'test@example.com', null, null, null, ['email' => ['from' => 'no-reply@example.com', 'senderName' => 'No-Reply']], [], ['tenant' => 'tenant-id', 'app' => 'app-id']))];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello!')];
        yield [new DummyMessage()];
    }

    public function testTriggerSendsJsonPayload()
    {
        $response = new MockResponse('{}', ['http_code' => 201]);
        $transport = self::createTransport(new MockHttpClient($response));
        $transport->send(new PushMessage('order', '{"order":{"id":42,"paid":false}}', new NovuOptions('subscriber')));

        $body = json_decode($response->getRequestOptions()['body'], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('subscriber', $body['to']['subscriberId']);
        $this->assertSame(['order' => ['id' => 42, 'paid' => false]], $body['payload']);
    }

    public function testEmptyPayloadAndOverridesAreNotSentAsLists()
    {
        $response = new MockResponse('{}', ['http_code' => 201]);
        $transport = self::createTransport(new MockHttpClient($response));
        $transport->send(new PushMessage('order', '[]', new NovuOptions('subscriber')));

        $body = json_decode($response->getRequestOptions()['body'], false, 512, \JSON_THROW_ON_ERROR);
        $this->assertNull($body->payload);
        $this->assertEquals(new \stdClass(), $body->overrides);
    }

    public function testWithErrorResponseThrows()
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['error' => 'Bad request', 'message' => 'subscriberId under property to is not configured']), ['http_code' => 400]));

        $transport = $this->createTransport($client);

        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/400: "subscriberId under property to is not configured"/');

        $transport->send(new PushMessage('test', '{}', new NovuOptions(123, null, null, 'test@example.com', null, null, null, ['email' => ['from' => 'no-reply@example.com', 'senderName' => 'No-Reply']], [], ['tenant' => 'tenant-id', 'app' => 'app-id'])));
    }

    public function testSendWithErrorResponseThatIsNotJson()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('<h1>Bad gateway</h1>', ['http_code' => 502])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to post the Novu message: "test" (502: "<h1>Bad gateway</h1>").');

        $transport->send(new PushMessage('test', '{}', new NovuOptions(123, null, null, 'test@example.com', null, null, null, ['email' => ['from' => 'no-reply@example.com', 'senderName' => 'No-Reply']], [])));
    }

    public function testSendWithUnreachableServer()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('', ['error' => 'Could not resolve host'])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Could not reach the remote Novu server.');

        $transport->send(new PushMessage('test', '{}', new NovuOptions(123, null, null, 'test@example.com', null, null, null, ['email' => ['from' => 'no-reply@example.com', 'senderName' => 'No-Reply']], [])));
    }
}
