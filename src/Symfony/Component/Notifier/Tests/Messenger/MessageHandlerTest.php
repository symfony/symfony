<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Messenger;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Exception\UnregisteredRecipientException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Messenger\MessageHandler;
use Symfony\Component\Notifier\Transport\TransportInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface as HttpClientTransportExceptionInterface;

class MessageHandlerTest extends TestCase
{
    #[DataProvider('provideRetryAfter')]
    public function testRateLimitedSendIsRetriedAfterTheRequestedDelay(string $retryAfter, int $expectedDelay)
    {
        $exception = $this->createTransportException(new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => $retryAfter]]));

        try {
            $this->handle($exception);
            $this->fail('The rate limited send should not have succeeded.');
        } catch (RecoverableMessageHandlingException $e) {
            $this->assertSame($exception, $e->getPrevious());
            $this->assertSame($exception->getMessage(), $e->getMessage());
            $this->assertSame($expectedDelay, $e->getRetryDelay());
        }
    }

    public static function provideRetryAfter(): iterable
    {
        yield 'seconds' => ['30', 30000];
        yield 'fraction of a second' => ['0.25', 250];
        yield 'zero' => ['0', 0];
        yield 'more than the largest integer' => ['1e500', \PHP_INT_MAX];
    }

    public function testRateLimitedSendIsRetriedAtTheRequestedDate()
    {
        $exception = $this->createTransportException(new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', time() + 60)]]));

        try {
            $this->handle($exception);
            $this->fail('The rate limited send should not have succeeded.');
        } catch (RecoverableMessageHandlingException $e) {
            $this->assertSame($exception, $e->getPrevious());
            $this->assertGreaterThan(30000, $e->getRetryDelay());
            $this->assertLessThanOrEqual(60000, $e->getRetryDelay());
        }
    }

    public function testSendToUnregisteredRecipientIsNotRetried()
    {
        $response = $this->createTransportException(new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => '30']]))->getResponse();
        $exception = new UnregisteredRecipientException('Unable to send the message.', $response);

        try {
            $this->handle($exception);
            $this->fail('The send to an unregistered recipient should not have succeeded.');
        } catch (UnrecoverableMessageHandlingException $e) {
            $this->assertSame($exception, $e->getPrevious());
            $this->assertSame($exception->getMessage(), $e->getMessage());
        }
    }

    #[DataProvider('provideOtherFailures')]
    public function testOtherFailuresAreNotChanged(MockResponse $response)
    {
        $exception = $this->createTransportException($response);

        $this->expectExceptionObject($exception);

        $this->handle($exception);
    }

    public static function provideOtherFailures(): iterable
    {
        yield 'no Retry-After header' => [new MockResponse('', ['http_code' => 429])];
        yield 'date in the past in the Retry-After header' => [new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT']])];
        yield 'nonexistent date in the Retry-After header' => [new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => \sprintf('Sun, 31 Feb %d 00:00:00 GMT', (int) gmdate('Y') + 1)]])];
        yield 'invalid time in the Retry-After header' => [new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => gmdate('D, d M Y 25:00:00 \G\M\T')]])];
        yield 'invalid Retry-After header' => [new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => 'soon']])];
        yield 'negative Retry-After header' => [new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After' => '-1']])];
        yield 'other status code' => [new MockResponse('', ['http_code' => 503, 'response_headers' => ['Retry-After' => '30']])];
        yield 'unreachable provider' => [new MockResponse('', ['error' => 'Could not resolve host'])];
    }

    private function createTransportException(MockResponse $mockResponse): TransportException
    {
        $response = (new MockHttpClient($mockResponse))->request('POST', 'https://example.com');

        try {
            $response->getStatusCode();
        } catch (HttpClientTransportExceptionInterface) {
        }

        return new TransportException('Unable to send the message.', $response);
    }

    private function handle(TransportException $exception): void
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willThrowException($exception);

        (new MessageHandler($transport))(new ChatMessage('Hello'));
    }
}
