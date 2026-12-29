<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Mastodon\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Notifier\Bridge\Mastodon\MastodonOptions;
use Symfony\Component\Notifier\Bridge\Mastodon\MastodonTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Quentin Dequippe <quentin@dequippe.tech>
 */
class MastodonTransportTest extends TransportTestCase
{
    public static function createTransport(?HttpClientInterface $client = null): MastodonTransport
    {
        return (new MastodonTransport('testAccessToken', $client ?? new MockHttpClient()))->setHost('host.test');
    }

    public static function toStringProvider(): iterable
    {
        yield ['mastodon://host.test', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello World!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('0611223344', 'Hello World!')];
        yield [new DummyMessage()];
    }

    public function testBasicStatus()
    {
        $transport = $this->createTransport(new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://host.test/api/v1/statuses', $url);
            $this->assertSame('{"status":"Hello World!"}', $options['body']);
            $this->assertArrayHasKey('authorization', $options['normalized_headers']);

            return new MockResponse('{"id":"103254962155278888"}');
        }));

        $result = $transport->send(new ChatMessage('Hello World!'));

        $this->assertSame('103254962155278888', $result->getMessageId());
    }

    public function testStatusWithPoll()
    {
        $transport = $this->createTransport(new MockHttpClient(function (string $method, string $url, array $options) {
            $this->assertSame('POST', $method);
            $this->assertSame('https://host.test/api/v1/statuses', $url);
            $this->assertSame('{"poll":{"options":["choice1","choice2"],"expires_in":3600},"status":"Hello World!"}', $options['body']);
            $this->assertArrayHasKey('authorization', $options['normalized_headers']);

            return new MockResponse('{"id":"103254962155278888"}');
        }));

        $options = (new MastodonOptions())
            ->poll(['choice1', 'choice2'], 3600);
        $result = $transport->send(new ChatMessage('Hello World!', $options));

        $this->assertSame('103254962155278888', $result->getMessageId());
    }

    public function testStatusWithMedia()
    {
        $transport = $this->createTransport(new MockHttpClient((function () {
            yield function (string $method, string $url, array $options) {
                $this->assertSame('POST', $method);
                $this->assertSame('https://host.test/api/v2/media', $url);
                $this->assertArrayHasKey('authorization', $options['normalized_headers']);

                return new MockResponse('{"id":"256"}');
            };

            yield function (string $method, string $url, array $options) {
                $this->assertSame('POST', $method);
                $this->assertSame('https://host.test/api/v1/statuses', $url);
                $this->assertSame('{"status":"Hello World!","media_ids":["256"]}', $options['body']);
                $this->assertArrayHasKey('authorization', $options['normalized_headers']);

                return new MockResponse('{"id":"103254962155278888"}');
            };
        })()));

        $options = (new MastodonOptions())
            ->attachMedia(new File(__DIR__.'/fixtures.gif'), new File(__DIR__.'/fixtures.gif'), 'A fixture', '1.0,0.75');
        $result = $transport->send(new ChatMessage('Hello World!', $options));

        $this->assertSame('103254962155278888', $result->getMessageId());
    }

    public function testStatusWaitsForMediaProcessing()
    {
        $pauses = [];
        $pause = static function (float $delay) use (&$pauses) {
            $pauses[] = $delay;
        };
        $transport = $this->createTransport(new MockHttpClient((function () use ($pause) {
            yield new MockResponse('{"id":"256"}', ['http_code' => 202]);

            foreach ([206, 200] as $code) {
                yield function (string $method, string $url, array $options) use ($code, $pause) {
                    $this->assertSame('GET', $method);
                    $this->assertSame('https://host.test/api/v1/media/256', $url);
                    $this->assertArrayHasKey('authorization', $options['normalized_headers']);

                    return new MockResponse('{"id":"256"}', ['http_code' => $code, 'pause_handler' => $pause]);
                };
            }

            yield function (string $method, string $url, array $options) {
                $this->assertSame('POST', $method);
                $this->assertSame('https://host.test/api/v1/statuses', $url);
                $this->assertSame('{"status":"Hello World!","media_ids":["256"]}', $options['body']);

                return new MockResponse('{"id":"123"}');
            };
        })()));

        $options = (new MastodonOptions())->attachMedia(new File(__DIR__.'/fixtures.gif'));
        $result = $transport->send(new ChatMessage('Hello World!', $options));

        $this->assertSame('123', $result->getMessageId());
        $this->assertSame([1.0, 2.0], $pauses);
    }

    public function testMediaProcessingFails()
    {
        $transport = $this->createTransport(new MockHttpClient([
            new MockResponse('{"id":"256"}', ['http_code' => 202]),
            function (string $method) {
                $this->assertSame('GET', $method);

                return new MockResponse('{"error":"Processing failed"}', ['http_code' => 422, 'pause_handler' => static function () {}]);
            },
        ]));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Processing failed');

        $options = (new MastodonOptions())->attachMedia(new File(__DIR__.'/fixtures.gif'));
        $transport->send(new ChatMessage('Hello World!', $options));
    }

    public function testMediaProcessingTimesOut()
    {
        $client = new MockHttpClient((static function () {
            yield new MockResponse('{"id":"256"}', ['http_code' => 202]);

            for ($i = 0; $i < 60; ++$i) {
                yield new MockResponse('{"id":"256"}', ['http_code' => 206, 'pause_handler' => static function () {}]);
            }
        })());

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('still processing');

        $options = (new MastodonOptions())->attachMedia(new File(__DIR__.'/fixtures.gif'));
        try {
            $this->createTransport($client)->send(new ChatMessage('Hello World!', $options));
        } finally {
            $this->assertSame(61, $client->getRequestsCount());
        }
    }

    #[TestWith(['"https://host.test/media/a.png"'])]
    #[TestWith(['null'])]
    public function testStatusIsPostedWhenMediaCannotBeRead(string $mediaUrl)
    {
        $transport = $this->createTransport(new MockHttpClient(static function (string $method, string $url) use ($mediaUrl) {
            if ('GET' === $method) {
                return new MockResponse('{"error":"Insufficient permissions: read:media."}', ['http_code' => 403, 'pause_handler' => static function () {}]);
            }

            return str_ends_with($url, '/media')
                ? new MockResponse('{"id":"256","url":'.$mediaUrl.'}', ['http_code' => 202])
                : new MockResponse('{"id":"123"}');
        }));

        $result = $transport->send(new ChatMessage('Hello World!', (new MastodonOptions())->attachMedia(new File(__DIR__.'/fixtures.gif'))));

        $this->assertSame('123', $result->getMessageId());
    }

    #[TestWith(['{"error":"The access token is invalid"}', 'Unable to post the Mastodon message: "The access token is invalid".'])]
    #[TestWith(['{"error":"invalid_token","error_description":"The access token is invalid"}', 'Unable to post the Mastodon message: "The access token is invalid" (invalid_token).'])]
    #[TestWith(['{"message":"Unauthenticated."}', 'Unable to post the Mastodon message: "{"message":"Unauthenticated."}".'])]
    public function testStatusWithErrorResponseThrows(string $body, string $expectedMessage)
    {
        $transport = $this->createTransport(new MockHttpClient(new MockResponse($body, ['http_code' => 401])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage($expectedMessage);

        $transport->send(new ChatMessage('Hello World!'));
    }

    public function testMediaUploadWithErrorResponseThrows()
    {
        $transport = $this->createTransport(new MockHttpClient(new MockResponse('{"error":"Validation failed: File content type is invalid"}', ['http_code' => 422])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to upload media as attachment: "Validation failed: File content type is invalid".');

        $transport->send(new ChatMessage('Hello World!', (new MastodonOptions())->attachMedia(new File(__DIR__.'/fixtures.gif'))));
    }
}
