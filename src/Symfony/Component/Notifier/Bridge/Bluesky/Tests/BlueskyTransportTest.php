<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Bluesky\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Notifier\Bridge\Bluesky\BlueskyOptions;
use Symfony\Component\Notifier\Bridge\Bluesky\BlueskyTransport;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Fixtures\TestOptions;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class BlueskyTransportTest extends TransportTestCase
{
    private static $clock;

    protected function setUp(): void
    {
        self::$clock = new MockClock(\DateTimeImmutable::createFromTimestamp(1714293617));
    }

    public static function createTransport(?HttpClientInterface $client = null): BlueskyTransport
    {
        $blueskyTransport = new BlueskyTransport('username', 'password', new NullLogger(), $client ?? new MockHttpClient(), null, self::$clock);
        $blueskyTransport->setHost('bsky.social');

        return $blueskyTransport;
    }

    public static function toStringProvider(): iterable
    {
        yield ['bluesky://bsky.social', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new ChatMessage('Hello!', new BlueskyOptions())];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('+33612345678', 'Hello!')];
        yield [new DummyMessage()];
    }

    public function testMessageWithForeignOptionsIsNotSupported()
    {
        $this->assertFalse(self::createTransport()->supports(new ChatMessage('Hello!', new TestOptions())));
    }

    public function testExceptionIsThrownWhenNoMessageIsSent()
    {
        $transport = self::createTransport();

        $this->expectException(LogicException::class);
        $transport->send($this->createStub(MessageInterface::class));
    }

    /**
     * Example from
     * - https://atproto.com/blog/create-post
     * - https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacets()
    {
        $input = '✨ example mentioning @atproto.com the URL 👨‍❤️‍👨 https://en.wikipedia.org/wiki/CBOR.';
        $expected =
            [
                [
                    'index' => ['byteStart' => 23, 'byteEnd' => 35],
                    'features' => [
                        ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did=>plc=>ewvi7nxzyoun6zhxrhs64oiz'],
                    ],
                ],
                [
                    'index' => ['byteStart' => 65, 'byteEnd' => 99],
                    'features' => [
                        ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://en.wikipedia.org/wiki/CBOR'],
                    ],
                ],
            ];
        $output = $this->parseFacets($input, new MockHttpClient(new JsonMockResponse(['did' => 'did=>plc=>ewvi7nxzyoun6zhxrhs64oiz'])));
        $this->assertEquals($expected, $output);
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsMultipleHandles()
    {
        $input = 'prefix @handle.example.com @handle.com suffix';
        $expected = [
            [
                'index' => ['byteStart' => 7, 'byteEnd' => 26],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did1'],
                ],
            ],
            [
                'index' => ['byteStart' => 27, 'byteEnd' => 38],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did2'],
                ],
            ],
        ];
        $output = $this->parseFacets($input, new MockHttpClient([new JsonMockResponse(['did' => 'did1']), new JsonMockResponse(['did' => 'did2'])]));
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsHandlesSharingAPrefixDoNotOverlap()
    {
        $input = 'hi @bob.test and @bob.test.example.org';
        $expected = [
            [
                'index' => ['byteStart' => 3, 'byteEnd' => 12],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did0'],
                ],
            ],
            [
                'index' => ['byteStart' => 17, 'byteEnd' => 38],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did0'],
                ],
            ],
        ];
        $output = $this->parseFacets($input, new MockHttpClient(static fn () => new JsonMockResponse(['did' => 'did0'])));
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsHandleInsideEmailIsNotAMention()
    {
        $input = 'write to me@foo.com or @foo.com';
        $expected = [
            [
                'index' => ['byteStart' => 23, 'byteEnd' => 31],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did0'],
                ],
            ],
        ];
        $output = $this->parseFacets($input, new MockHttpClient(static fn () => new JsonMockResponse(['did' => 'did0'])));
        $this->assertEquals($expected, $output);
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsNoHandles()
    {
        $input = 'handle.example.com';
        $expected = [];
        $output = $this->parseFacets($input, new MockHttpClient([new JsonMockResponse(['did' => 'no_value'])]));
        $this->assertEquals($expected, $output);
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsInvalidHandle()
    {
        $input = '@bare';
        $expected = [];
        $output = $this->parseFacets($input, new MockHttpClient([new JsonMockResponse(['did' => 'no_value'])]));
        $this->assertEquals($expected, $output);

        $input = 'email@example.com';
        $expected = [];
        $output = $this->parseFacets($input, new MockHttpClient([new JsonMockResponse(['did' => 'no_value'])]));
        $this->assertEquals($expected, $output);
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsMentionWithEmoji()
    {
        $input = '💩💩💩 @handle.example.com';
        $expected = [
            [
                'index' => ['byteStart' => 13, 'byteEnd' => 32],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did0'],
                ],
            ],
        ];
        $output = $this->parseFacets($input, new MockHttpClient([new JsonMockResponse(['did' => 'did0'])]));
        $this->assertEquals($expected, $output);
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsWithEmail()
    {
        $input = 'cc:@example.com';
        $expected = [
            [
                'index' => ['byteStart' => 3, 'byteEnd' => 15],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did0'],
                ],
            ],
        ];
        $output = $this->parseFacets($input, new MockHttpClient([new JsonMockResponse(['did' => 'did0'])]));
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsMentionAtTheStartOfTheText()
    {
        $input = '@atproto.com thanks for the review';
        $expected = [
            [
                'index' => ['byteStart' => 0, 'byteEnd' => 12],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#mention', 'did' => 'did0'],
                ],
            ],
        ];
        $output = $this->parseFacets($input, new MockHttpClient([new JsonMockResponse(['did' => 'did0'])]));
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsUrlAtTheStartOfTheText()
    {
        $input = 'https://symfony.com/blog is live';
        $expected = [
            [
                'index' => ['byteStart' => 0, 'byteEnd' => 24],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://symfony.com/blog'],
                ],
            ],
        ];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsUrl()
    {
        $input = 'prefix https://example.com/index.html http://bsky.app suffix';
        $expected = [
            [
                'index' => ['byteStart' => 7, 'byteEnd' => 37],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://example.com/index.html'],
                ],
            ],
            [
                'index' => ['byteStart' => 38, 'byteEnd' => 53],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'http://bsky.app'],
                ],
            ],
        ];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsNoUrls()
    {
        $input = 'example.com';
        $expected = [];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);

        $input = 'runonhttp://blah.comcontinuesafter';
        $expected = [];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsUrlWithEmoji()
    {
        $input = '💩💩💩 http://bsky.app';
        $expected = [
            [
                'index' => ['byteStart' => 13, 'byteEnd' => 28],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'http://bsky.app']],
            ],
        ];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsHashTags()
    {
        // "#123" gets no facet: a tag needs at least one character that is neither a digit nor punctuation
        $input = 'Salut #test #123 #テスト http://bsky.app';
        $expected = [
            [
                'index' => ['byteStart' => 6, 'byteEnd' => 11],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'test'],
                ],
            ],
            [
                'index' => ['byteStart' => 17, 'byteEnd' => 27],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'テスト'],
                ],
            ],
            [
                'index' => ['byteStart' => 28, 'byteEnd' => 43],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'http://bsky.app'],
                ],
            ],
        ];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsHashTagWithEmoji()
    {
        $input = '💩💩💩 #tag';
        $expected = [
            [
                'index' => ['byteStart' => 13, 'byteEnd' => 17],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'tag'],
                ],
            ],
        ];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsHashTagsSharingAPrefixDoNotOverlap()
    {
        $input = '#php #php8 #php84';
        $expected = [
            [
                'index' => ['byteStart' => 0, 'byteEnd' => 4],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'php'],
                ],
            ],
            [
                'index' => ['byteStart' => 5, 'byteEnd' => 10],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'php8'],
                ],
            ],
            [
                'index' => ['byteStart' => 11, 'byteEnd' => 17],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'php84'],
                ],
            ],
        ];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsHashTagInsideUrlIsNotATag()
    {
        $input = 'go http://bsky.app#fragment #fragment';
        $expected = [
            [
                'index' => ['byteStart' => 3, 'byteEnd' => 27],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'http://bsky.app#fragment'],
                ],
            ],
            [
                'index' => ['byteStart' => 28, 'byteEnd' => 37],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => 'fragment'],
                ],
            ],
        ];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsUrlWithALongTopLevelDomain()
    {
        $input = 'read https://example.technology/blog?page=2.';
        $expected = [
            [
                'index' => ['byteStart' => 5, 'byteEnd' => 43],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://example.technology/blog?page=2'],
                ],
            ],
        ];
        $this->assertEquals($expected, $this->parseFacets($input));
    }

    public function testParseFacetsUrlsSharingAPrefixDoNotOverlap()
    {
        $input = 'a https://ex.com b https://ex.com/x';
        $expected = [
            [
                'index' => ['byteStart' => 2, 'byteEnd' => 16],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://ex.com'],
                ],
            ],
            [
                'index' => ['byteStart' => 19, 'byteEnd' => 35],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://ex.com/x'],
                ],
            ],
        ];
        $output = $this->parseFacets($input);
        $this->assertEquals($expected, $output);
    }

    public function testParseFacetsHashTagBoundaries()
    {
        $input = '#foo_bar #foo-bar ＃fullwidth #tag. #ab😀cd';
        $output = $this->parseFacets($input);

        $this->assertSame(
            ['foo_bar', 'foo-bar', 'fullwidth', 'tag', 'ab😀cd'],
            array_map(static fn (array $facet) => $facet['features'][0]['tag'], $output),
        );
    }

    public function testParseFacetsHashTagTooLongIsSkipped()
    {
        $this->assertSame([], $this->parseFacets('ok #'.str_repeat('a', 641)));
        $this->assertSame([], $this->parseFacets('ok #'.str_repeat('é', 65)));
        $this->assertNotSame([], $this->parseFacets('ok #'.str_repeat('a', 64)));
    }

    /**
     * Example from https://github.com/bluesky-social/atproto-website/blob/main/examples/create_bsky_post.py.
     */
    public function testParseFacetsUrlWithTrickyRegex()
    {
        $input = 'ref [https://bsky.app]';
        $expected = [
            [
                'index' => ['byteStart' => 5, 'byteEnd' => 21],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://bsky.app']],
            ],
        ];
        $this->assertEquals($expected, $this->parseFacets($input));

        $input = 'ref (https://bsky.app/)';
        $expected = [
            [
                'index' => ['byteStart' => 5, 'byteEnd' => 22],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://bsky.app/']],
            ],
        ];
        $this->assertEquals($expected, $this->parseFacets($input));

        $input = 'ends https://bsky.app. what else?';
        $expected = [
            [
                'index' => ['byteStart' => 5, 'byteEnd' => 21],
                'features' => [
                    ['$type' => 'app.bsky.richtext.facet#link', 'uri' => 'https://bsky.app']],
            ],
        ];
        $this->assertEquals($expected, $this->parseFacets($input));
    }

    #[DataProvider('sendMessageWithEmbedDataProvider')]
    public function testWithEmbed(BlueskyOptions $blueskyOptions, string $expectedJsonResponse)
    {
        // realistic sample values taken from https://docs.bsky.app/docs/advanced-guides/posts#post-record-structure
        $recordUri = 'at://did:plc:u5cwb2mwiv2bfq53cjufe6yn/app.bsky.feed.post/3k4duaz5vfs2b';
        $recordCid = 'bafyreibjifzpqj6o6wcq3hejh7y4z4z2vmiklkvykc57tw3pcbx3kxifpm';

        $transport = $this->createTransport(new MockHttpClient((function () use ($recordUri, $recordCid, $expectedJsonResponse) {
            yield function (string $method, string $url, array $options) {
                $this->assertSame('POST', $method);
                $this->assertSame('https://bsky.social/xrpc/com.atproto.server.createSession', $url);

                return new JsonMockResponse(['accessJwt' => 'foo']);
            };

            yield function (string $method, string $url, array $options) {
                $this->assertSame('POST', $method);
                $this->assertSame('https://bsky.social/xrpc/com.atproto.repo.uploadBlob', $url);
                $this->assertArrayHasKey('authorization', $options['normalized_headers']);

                return new JsonMockResponse(['blob' => [
                    '$type' => 'blob',
                    'ref' => [
                        '$link' => 'bafkreibabalobzn6cd366ukcsjycp4yymjymgfxcv6xczmlgpemzkz3cfa',
                    ],
                    'mimeType' => 'image/png',
                    'size' => 760898,
                ]]);
            };

            yield function (string $method, string $url, array $options) use ($recordUri, $recordCid, $expectedJsonResponse) {
                $this->assertSame('POST', $method);
                $this->assertSame('https://bsky.social/xrpc/com.atproto.repo.createRecord', $url);
                $this->assertArrayHasKey('authorization', $options['normalized_headers']);
                $this->assertSame($expectedJsonResponse, $options['body']);

                return new JsonMockResponse(['uri' => $recordUri, 'cid' => $recordCid]);
            };
        })()));

        $result = $transport->send(new ChatMessage('Hello World!', $blueskyOptions));

        $this->assertSame($recordUri, $result->getMessageId());
    }

    public function testReturnedMessageId()
    {
        // realistic sample values taken from https://docs.bsky.app/docs/advanced-guides/posts#post-record-structure
        $recordUri = 'at://did:plc:u5cwb2mwiv2bfq53cjufe6yn/app.bsky.feed.post/3k4duaz5vfs2b';
        $recordCid = 'bafyreibjifzpqj6o6wcq3hejh7y4z4z2vmiklkvykc57tw3pcbx3kxifpm';

        $client = new MockHttpClient(static fn () => new JsonMockResponse([
            'uri' => $recordUri,
            'cid' => $recordCid,
        ]));

        $transport = self::createTransport($client);
        $message = $transport->send(new ChatMessage('Hello!'));

        $this->assertSame($recordUri, $message->getMessageId());
        $this->assertSame($recordCid, $message->getInfo('cid'));
    }

    #[DataProvider('provideExpiredSessionOptions')]
    public function testExpiredSessionIsRenewed(?BlueskyOptions $options, array $expectedRequests)
    {
        $requests = [];
        $validToken = 'token1';
        $sessions = 0;
        $transport = self::createTransport(new MockHttpClient(static function (string $method, string $url, array $requestOptions) use (&$requests, &$validToken, &$sessions) {
            $requests[] = $endpoint = substr(strrchr($url, '.'), 1);

            if ('createSession' === $endpoint) {
                return new JsonMockResponse(['accessJwt' => $validToken = 'token'.++$sessions, 'did' => 'did:plc:foo']);
            }

            if ('Authorization: Bearer '.$validToken !== $requestOptions['normalized_headers']['authorization'][0]) {
                return new JsonMockResponse(['error' => 'ExpiredToken', 'message' => 'Token has expired'], ['http_code' => 400]);
            }

            return new JsonMockResponse('uploadBlob' === $endpoint ? ['blob' => ['$type' => 'blob']] : ['cid' => 'cid', 'uri' => 'at://post']);
        }));

        $transport->send(new ChatMessage('First post'));
        $validToken = null;
        $requests = [];

        $this->assertSame('at://post', $transport->send(new ChatMessage('Second post', $options))->getMessageId());
        $this->assertSame($expectedRequests, $requests);
    }

    public static function provideExpiredSessionOptions(): iterable
    {
        yield 'text' => [null, ['createRecord', 'createSession', 'createRecord']];
        yield 'media' => [(new BlueskyOptions())->attachMedia(new File(__DIR__.'/fixtures.gif'), 'A fixture'), ['uploadBlob', 'createSession', 'uploadBlob', 'createRecord']];
        yield 'card' => [(new BlueskyOptions())->attachCard('https://example.com', new File(__DIR__.'/fixtures.gif')), ['uploadBlob', 'createSession', 'uploadBlob', 'createRecord']];
    }

    public function testExpiredSessionIsRenewedOnlyOnce()
    {
        $requests = 0;
        $transport = self::createTransport(new MockHttpClient(static function (string $method, string $url) use (&$requests) {
            ++$requests;

            return match (true) {
                str_ends_with($url, 'createSession') => new JsonMockResponse(['accessJwt' => 'foo']),
                2 === $requests => new JsonMockResponse(['cid' => 'cid', 'uri' => 'at://post']),
                default => new JsonMockResponse(['error' => 'ExpiredToken', 'message' => 'Token has expired'], ['http_code' => 400]),
            };
        }));
        $transport->send(new ChatMessage('First post'));

        try {
            $transport->send(new ChatMessage('Second post'));
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('ExpiredToken', $e->getMessage());
        }

        $this->assertSame(5, $requests);
    }

    public function testSessionIsNotRenewedOnOtherErrors()
    {
        $client = new MockHttpClient([
            new JsonMockResponse(['accessJwt' => 'foo']),
            new JsonMockResponse(['cid' => 'cid', 'uri' => 'at://post']),
            new JsonMockResponse(['error' => 'InvalidRequest', 'message' => 'Invalid record'], ['http_code' => 400]),
        ]);
        $transport = self::createTransport($client);
        $transport->send(new ChatMessage('First post'));

        try {
            $transport->send(new ChatMessage('Second post'));
            $this->fail('A TransportException should have been thrown.');
        } catch (TransportException $e) {
            $this->assertStringContainsString('InvalidRequest', $e->getMessage());
        }

        $this->assertSame(3, $client->getRequestsCount());
    }

    public function testCreatedAtIsSentInUtc()
    {
        $client = new MockHttpClient((function () {
            yield static fn () => new JsonMockResponse(['accessJwt' => 'foo']);

            yield function (string $method, string $url, array $options) {
                $this->assertSame('https://bsky.social/xrpc/com.atproto.repo.createRecord', $url);
                $this->assertSame('2024-01-01T11:00:00.000000Z', json_decode($options['body'], true)['record']['createdAt']);

                return new JsonMockResponse(['uri' => 'at://foo', 'cid' => 'bar']);
            };
        })());

        $transport = new BlueskyTransport('username', 'password', new NullLogger(), $client, null, new MockClock('2024-01-01 12:00:00', 'Europe/Paris'));
        $transport->setHost('bsky.social');

        $this->assertSame('at://foo', $transport->send(new ChatMessage('Hello!'))->getMessageId());
    }

    public static function sendMessageWithEmbedDataProvider(): iterable
    {
        yield 'With media' => [
            'blueskyOptions' => (new BlueskyOptions())->attachMedia(new File(__DIR__.'/fixtures.gif'), 'A fixture'),
            'expectedJsonResponse' => '{"repo":null,"collection":"app.bsky.feed.post","record":{"$type":"app.bsky.feed.post","text":"Hello World!","createdAt":"2024-04-28T08:40:17.000000Z","embed":{"$type":"app.bsky.embed.images","images":[{"alt":"A fixture","image":{"$type":"blob","ref":{"$link":"bafkreibabalobzn6cd366ukcsjycp4yymjymgfxcv6xczmlgpemzkz3cfa"},"mimeType":"image\/png","size":760898}}]}}}',
        ];

        yield 'With website preview card and all optional informations' => [
            'blueskyOptions' => (new BlueskyOptions())
                ->attachCard(
                    'https://example.com',
                    new File(__DIR__.'/fixtures.gif'),
                    'Fork me im famous',
                    'Click here to go to website!'
                ),
            'expectedJsonResponse' => '{"repo":null,"collection":"app.bsky.feed.post","record":{"$type":"app.bsky.feed.post","text":"Hello World!","createdAt":"2024-04-28T08:40:17.000000Z","embed":{"$type":"app.bsky.embed.external","external":{"uri":"https:\/\/example.com","title":"Fork me im famous","description":"Click here to go to website!","thumb":{"$type":"blob","ref":{"$link":"bafkreibabalobzn6cd366ukcsjycp4yymjymgfxcv6xczmlgpemzkz3cfa"},"mimeType":"image\/png","size":760898}}}}}',
        ];

        yield 'With website preview card and minimal information' => [
            'blueskyOptions' => (new BlueskyOptions())
                ->attachCard(
                    'https://example.com',
                    new File(__DIR__.'/fixtures.gif')
                ),
            'expectedJsonResponse' => '{"repo":null,"collection":"app.bsky.feed.post","record":{"$type":"app.bsky.feed.post","text":"Hello World!","createdAt":"2024-04-28T08:40:17.000000Z","embed":{"$type":"app.bsky.embed.external","external":{"uri":"https:\/\/example.com","title":"","description":"","thumb":{"$type":"blob","ref":{"$link":"bafkreibabalobzn6cd366ukcsjycp4yymjymgfxcv6xczmlgpemzkz3cfa"},"mimeType":"image\/png","size":760898}}}}}',
        ];
    }

    /**
     * A small helper function to test BlueskyTransport::parseFacets().
     */
    private function parseFacets(string $input, ?HttpClientInterface $httpClient = null): array
    {
        $class = new \ReflectionClass(BlueskyTransport::class);
        $method = $class->getMethod('parseFacets');

        $object = $class->newInstance('user', 'pass', new NullLogger(), $httpClient ?? new MockHttpClient([]));

        return $method->invoke($object, $input);
    }
}
