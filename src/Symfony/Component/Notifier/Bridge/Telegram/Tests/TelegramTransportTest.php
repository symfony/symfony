<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Telegram\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Telegram\Reply\Markup\Button\InlineKeyboardButton;
use Symfony\Component\Notifier\Bridge\Telegram\Reply\Markup\ForceReply;
use Symfony\Component\Notifier\Bridge\Telegram\Reply\Markup\InlineKeyboardMarkup;
use Symfony\Component\Notifier\Bridge\Telegram\TelegramOptions;
use Symfony\Component\Notifier\Bridge\Telegram\TelegramTransport;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Exception\MultipleExclusiveOptionsUsedException;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class TelegramTransportTest extends TransportTestCase
{
    private const FIXTURE_FILE = __DIR__.'/Fixtures/image.png';

    public static function createTransport(?HttpClientInterface $client = null, ?string $channel = null, bool $disableHttps = false): TelegramTransport
    {
        return new TelegramTransport('token', $channel, $client ?? new MockHttpClient(), disableHttps: $disableHttps);
    }

    public static function toStringProvider(): iterable
    {
        yield ['telegram://api.telegram.org', self::createTransport()];
        yield ['telegram://api.telegram.org?channel=testChannel', self::createTransport(null, 'testChannel')];
        yield ['telegram://api.telegram.org?ssl=false', self::createTransport(null, null, true)];
        yield ['telegram://api.telegram.org?channel=testChannel&ssl=false', self::createTransport(null, 'testChannel', true)];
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

    public function testSendWithErrorResponseThrowsTransportException()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/post.+testDescription.+400/');

        $client = new MockHttpClient(new MockResponse(json_encode(['description' => 'testDescription', 'error_code' => 400]), ['http_code' => 400]));

        $transport = self::createTransport($client, 'testChannel');

        $transport->send(new ChatMessage('testMessage'));
    }

    public function testSendWithErrorResponseThrowsTransportExceptionForEdit()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessageMatches('/edit.+testDescription.+404/');

        $client = new MockHttpClient(new MockResponse(json_encode(['description' => 'testDescription', 'error_code' => 404]), ['http_code' => 400]));

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage(
            'testMessage',
            (new TelegramOptions())->edit(123))
        );
    }

    public function testSendWithOptions()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => [
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
                'text' => 'Hello from Bot!',
            ],
        ]);

        $expectedBody = [
            'chat_id' => 'testChannel',
            'text' => 'testMessage',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody): ResponseInterface {
            $this->assertStringEndsWith('/sendMessage', $url);
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = self::createTransport($client, 'testChannel');

        $sentMessage = $transport->send(new ChatMessage('testMessage'));

        $this->assertEquals(1, $sentMessage->getMessageId());
        $this->assertSame('telegram://api.telegram.org?channel=testChannel', $sentMessage->getTransport());
    }

    public function testSendWithOptionForEditMessage()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => [
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
                'text' => 'Hello from Bot!',
            ],
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response): ResponseInterface {
            $this->assertStringEndsWith('/editMessageText', $url);
            $this->assertEqualsCanonicalizing([
                'chat_id' => 'testChannel',
                'message_id' => 123,
                'text' => 'testMessage',
                'parse_mode' => 'MarkdownV2',
            ], json_decode($options['body'], true));

            return $response;
        });

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage(
            'testMessage',
            (new TelegramOptions())->edit(123)
        ));
    }

    /**
     * @return iterable<string, array{messageOptions: TelegramOptions, expectedMedia: array<string, string>}>
     */
    public static function editMessageMediaProvider(): iterable
    {
        $types = [
            'photo' => (new TelegramOptions())->edit(123)->photo('https://localhost/photo.png'),
            'video' => (new TelegramOptions())->edit(123)->video('https://localhost/video.mp4'),
            'document' => (new TelegramOptions())->edit(123)->document('https://localhost/document.odt'),
            'audio' => (new TelegramOptions())->edit(123)->audio('https://localhost/audio.ogg'),
            'animation' => (new TelegramOptions())->edit(123)->animation('https://localhost/animation.gif'),
        ];

        foreach ($types as $type => $messageOptions) {
            $media = $messageOptions->toArray()[$type];

            yield $type.' by http url' => [
                'messageOptions' => $messageOptions,
                'expectedMedia' => [
                    'type' => $type,
                    'media' => $media,
                    'caption' => 'testMessage',
                    'parse_mode' => 'MarkdownV2',
                ],
            ];

            yield $type.' by file id' => [
                'messageOptions' => (new TelegramOptions())->edit(123)->{$type}('ABCDEF'),
                'expectedMedia' => [
                    'type' => $type,
                    'media' => 'ABCDEF',
                    'caption' => 'testMessage',
                    'parse_mode' => 'MarkdownV2',
                ],
            ];
        }
    }

    #[DataProvider('editMessageMediaProvider')]
    public function testSendWithOptionForEditMessageMedia(TelegramOptions $messageOptions, array $expectedMedia)
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => ['message_id' => 123],
        ]);

        $expectedBody = [
            'chat_id' => 'testChannel',
            'message_id' => 123,
            'media' => $expectedMedia,
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody): ResponseInterface {
            $this->assertStringEndsWith('/editMessageMedia', $url);
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage('testMessage', $messageOptions));
    }

    public function testSendWithOptionForEditMessageMediaEscapesCaptionOnce()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => ['message_id' => 123],
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response): ResponseInterface {
            $this->assertStringEndsWith('/editMessageMedia', $url);
            $body = json_decode($options['body'], true);
            $this->assertSame('I contain a \\. and a \\!', $body['media']['caption']);
            $this->assertArrayNotHasKey('caption', $body);
            $this->assertArrayNotHasKey('photo', $body);
            $this->assertArrayNotHasKey('parse_mode', $body);

            return $response;
        });

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage(
            'I contain a . and a !',
            (new TelegramOptions())->edit(123)->photo('https://localhost/photo.png')
        ));
    }

    public function testSendWithOptionForEditMessageCaption()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => ['message_id' => 123],
        ]);

        $expectedBody = [
            'chat_id' => 'testChannel',
            'message_id' => 123,
            'caption' => 'testMessage',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody): ResponseInterface {
            $this->assertStringEndsWith('/editMessageCaption', $url);
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage(
            'testMessage',
            (new TelegramOptions())->editCaption(123)
        ));
    }

    public function testSendWithOptionForEditMessageMediaWithSpoiler()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => ['message_id' => 123],
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response): ResponseInterface {
            $this->assertStringEndsWith('/editMessageMedia', $url);
            $body = json_decode($options['body'], true);
            $this->assertTrue($body['media']['has_spoiler']);
            $this->assertArrayNotHasKey('has_spoiler', $body);

            return $response;
        });

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage(
            'testMessage',
            (new TelegramOptions())->edit(123)->photo('https://localhost/photo.png')->hasSpoiler(true)
        ));
    }

    public function testSendWithOptionForEditMessageMediaKeepsReplyMarkupTopLevel()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => ['message_id' => 123],
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response): ResponseInterface {
            $this->assertStringEndsWith('/editMessageMedia', $url);
            $body = json_decode($options['body'], true);
            $this->assertArrayHasKey('reply_markup', $body);
            $this->assertArrayNotHasKey('reply_markup', $body['media']);

            return $response;
        });

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage(
            'testMessage',
            (new TelegramOptions())
                ->edit(123)
                ->photo('https://localhost/photo.png')
                ->replyMarkup((new InlineKeyboardMarkup())->inlineKeyboard([
                    (new InlineKeyboardButton('Click'))->callbackData('click'),
                ]))
        ));
    }

    public function testSendWithOptionForEditMessageCaptionWithHtmlParseModeDoesNotEscape()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => ['message_id' => 123],
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response): ResponseInterface {
            $this->assertStringEndsWith('/editMessageCaption', $url);
            $this->assertEqualsCanonicalizing([
                'chat_id' => 'testChannel',
                'message_id' => 123,
                'caption' => 'I contain a . and a !',
                'parse_mode' => 'HTML',
            ], json_decode($options['body'], true));

            return $response;
        });

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage(
            'I contain a . and a !',
            (new TelegramOptions())->parseMode(TelegramOptions::PARSE_MODE_HTML)->editCaption(123)
        ));
    }

    public function testSendWithOptionForEditMessageMediaByLocalUploadThrows()
    {
        $client = new MockHttpClient(static function (): ResponseInterface {
            self::fail('Telegram API should not be called');
        });

        $transport = $this->createTransport($client, 'testChannel');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Editing a message with a locally uploaded media is not supported yet');
        $transport->send(new ChatMessage(
            'testMessage',
            (new TelegramOptions())->edit(123)->uploadPhoto(self::FIXTURE_FILE)
        ));
    }

    public function testSendWithOptionToAnswerCallbackQuery()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => true,
        ]);

        $client = new MockHttpClient(function (string $method, string $url) use ($response): ResponseInterface {
            $this->assertStringEndsWith('/answerCallbackQuery', $url);

            return $response;
        });

        $transport = $this->createTransport($client, 'testChannel');
        $transport->send(new ChatMessage(
            'testMessage',
            (new TelegramOptions())->answerCallbackQuery('123', true, 1)
        ));
    }

    #[TestWith([null])]
    #[TestWith([TelegramOptions::PARSE_MODE_MARKDOWN_V2])]
    public function testAnswerToCallbackQueryIsPlainText(?string $parseMode)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertSame('Saved! See order #1042 (2 items).', json_decode($options['body'], true)['text']);

            return new JsonMockResponse(['ok' => true, 'result' => true]);
        });

        $options = (new TelegramOptions())->answerCallbackQuery('123');
        if (null !== $parseMode) {
            $options->parseMode($parseMode);
        }

        self::createTransport($client, 'testChannel')->send(new ChatMessage('Saved! See order #1042 (2 items).', $options));
    }

    public function testSendWithChannelOverride()
    {
        $channelOverride = 'channelOverride';

        $response = new JsonMockResponse([
            'ok' => true,
            'result' => [
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
                'text' => 'Hello from Bot!',
            ],
        ]);

        $expectedBody = [
            'chat_id' => $channelOverride,
            'text' => 'testMessage',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody): ResponseInterface {
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = self::createTransport($client, 'defaultChannel');

        $messageOptions = new TelegramOptions();
        $messageOptions->chatId($channelOverride);

        $sentMessage = $transport->send(new ChatMessage('testMessage', $messageOptions));

        $this->assertEquals(1, $sentMessage->getMessageId());
        $this->assertSame('telegram://api.telegram.org?channel=defaultChannel', $sentMessage->getTransport());
    }

    public function testSendWithMarkdownShouldEscapeSpecialCharacters()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => [
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
                'text' => 'Hello from Bot!',
            ],
        ]);

        $expectedBody = [
            'chat_id' => 'testChannel',
            'text' => 'I contain special characters _ * [ ] \( \) ~ ` \> \# \+ \- \= \| \{ \} \. \! \ to send\.',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody): ResponseInterface {
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = self::createTransport($client, 'testChannel');

        $transport->send(new ChatMessage('I contain special characters _ * [ ] ( ) ~ ` > # + - = | { } . ! \\ to send.'));
    }

    public function testSendWithMarkdownEscapesReservedCharactersButNotMarkup()
    {
        $cases = [
            'plain text' => ['Hello world. Cost: 10 EUR!', 'Hello world\. Cost: 10 EUR\!'],
            'digits and unreserved punctuation' => ['v1.2.3 at 10:30, a/b; x<y', 'v1\.2\.3 at 10:30, a/b; x<y'],
            'already escaped' => ['Version 1\.2 and \\\\.', 'Version 1\.2 and \\\\\.'],
            'paired markup' => ['*bold* _italic_ __underline__ `code` ~strike~ ||spoiler|| [link](https://symfony.com/)', '*bold* _italic_ __underline__ `code` ~strike~ ||spoiler|| [link](https://symfony\.com/)'],
            'block quotation' => [">Quote\n>More\n**>Expandable\n>Last line||", ">Quote\n>More\n**>Expandable\n>Last line||"],
            'parentheses' => ['Order (#42) from Jane :)', 'Order \(\#42\) from Jane :\)'],
            'parentheses next to a link' => ['[docs (en)](https://symfony.com/) (new), [1] (a)', '[docs \(en\)](https://symfony\.com/) \(new\), [1] \(a\)'],
            'escaped parentheses' => ['\(a\) [b](https://example.com/\(c\))', '\(a\) [b](https://example\.com/\(c\))'],
            'reserved characters outside markup' => ['a > b, a | b, a ! b, **> c', 'a \> b, a \| b, a \! b, **\> c'],
            'custom emoji' => ['![👍](tg://emoji?id=5368324170671202286)', '![👍](tg://emoji?id\=5368324170671202286)'],
        ];

        foreach ($cases as $case => [$subject, $expectedText]) {
            $sentText = null;
            $client = new MockHttpClient(static function (string $method, string $url, array $options = []) use (&$sentText): ResponseInterface {
                $sentText = json_decode($options['body'], true)['text'];

                return new JsonMockResponse(['ok' => true, 'result' => ['message_id' => 1]]);
            });

            self::createTransport($client, 'testChannel')->send(new ChatMessage($subject));

            $this->assertSame($expectedText, $sentText, $case);
        }
    }

    /**
     * @return array<array<string, array{messageOptions: TelegramOptions, endpoint: string, expectedBody: array<mixed>, responseContent: array<mixed>}>>
     */
    public static function sendFileByHttpUrlProvider(): array
    {
        return [
            'photo' => [
                'messageOptions' => (new TelegramOptions())->photo('https://localhost/photo.png')->hasSpoiler(true),
                'endpoint' => 'sendPhoto',
                'expectedBody' => [
                    'photo' => 'https://localhost/photo.png',
                    'has_spoiler' => true,
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'photo' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'width' => 90,
                        'height' => 51,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'video' => [
                'messageOptions' => (new TelegramOptions())->video('https://localhost/video.mp4'),
                'endpoint' => 'sendVideo',
                'expectedBody' => [
                    'video' => 'https://localhost/video.mp4',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'video' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'width' => 90,
                        'height' => 51,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'animation' => [
                'messageOptions' => (new TelegramOptions())->animation('https://localhost/animation.gif'),
                'endpoint' => 'sendAnimation',
                'expectedBody' => [
                    'animation' => 'https://localhost/animation.gif',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'animation' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'audio' => [
                'messageOptions' => (new TelegramOptions())->audio('https://localhost/audio.ogg'),
                'endpoint' => 'sendAudio',
                'expectedBody' => [
                    'audio' => 'https://localhost/audio.ogg',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'audio' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'document' => [
                'messageOptions' => (new TelegramOptions())->document('https://localhost/document.odt'),
                'endpoint' => 'sendDocument',
                'expectedBody' => [
                    'document' => 'https://localhost/document.odt',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'document' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'file_name' => 'document.odt',
                        'mime_type' => 'application/vnd.oasis.opendocument.text',
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'sticker' => [
                'messageOptions' => (new TelegramOptions())->sticker('https://localhost/sticker.webp', '🤖'),
                'endpoint' => 'sendSticker',
                'expectedBody' => [
                    'sticker' => 'https://localhost/sticker.webp',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'emoji' => '🤖',
                ],
                'responseContent' => [
                    'sticker' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'width' => 100,
                        'height' => 110,
                        'is_animated' => false,
                        'is_video' => false,
                        'emoji' => '🤖',
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'sticker-without-emoji' => [
                'messageOptions' => (new TelegramOptions())->sticker('https://localhost/sticker.webp'),
                'endpoint' => 'sendSticker',
                'expectedBody' => [
                    'sticker' => 'https://localhost/sticker.webp',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                ],
                'responseContent' => [
                    'sticker' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'width' => 100,
                        'height' => 110,
                        'is_animated' => false,
                        'is_video' => false,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
        ];
    }

    #[DataProvider('sendFileByHttpUrlProvider')]
    public function testSendFileByHttpUrlWithOptions(
        TelegramOptions $messageOptions,
        string $endpoint,
        array $expectedBody,
        array $responseContent,
    ) {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => array_merge([
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'is_bot' => true,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
            ], $responseContent),
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody, $endpoint): ResponseInterface {
            $this->assertStringEndsWith($endpoint, $url);
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = self::createTransport($client, 'testChannel');
        $sentMessage = $transport->send(new ChatMessage('testMessage', $messageOptions));

        $this->assertEquals(1, $sentMessage->getMessageId());
        $this->assertSame('telegram://api.telegram.org?channel=testChannel', $sentMessage->getTransport());
    }

    /**
     * @return array<array<string, array{messageOptions: TelegramOptions, endpoint: string, expectedBody: array<mixed>, responseContent: array<mixed>}>>
     */
    public static function sendFileByFileIdProvider(): array
    {
        return [
            'photo' => [
                'messageOptions' => (new TelegramOptions())->photo('ABCDEF')->hasSpoiler(true),
                'endpoint' => 'sendPhoto',
                'expectedBody' => [
                    'photo' => 'ABCDEF',
                    'has_spoiler' => true,
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'photo' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'width' => 90,
                        'height' => 51,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'video' => [
                'messageOptions' => (new TelegramOptions())->video('ABCDEF'),
                'endpoint' => 'sendVideo',
                'expectedBody' => [
                    'video' => 'ABCDEF',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'video' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'animation' => [
                'messageOptions' => (new TelegramOptions())->animation('ABCDEF'),
                'endpoint' => 'sendAnimation',
                'expectedBody' => [
                    'animation' => 'ABCDEF',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'animation' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'audio' => [
                'messageOptions' => (new TelegramOptions())->audio('ABCDEF'),
                'endpoint' => 'sendAudio',
                'expectedBody' => [
                    'audio' => 'ABCDEF',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'audio' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'document' => [
                'messageOptions' => (new TelegramOptions())->document('ABCDEF'),
                'endpoint' => 'sendDocument',
                'expectedBody' => [
                    'document' => 'ABCDEF',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'document' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'file_name' => 'document.odt',
                        'mime_type' => 'application/vnd.oasis.opendocument.text',
                    ],
                    'caption' => 'testMessage',
                ],
            ],
        ];
    }

    #[DataProvider('sendFileByFileIdProvider')]
    public function testSendFileByFileIdWithOptions(
        TelegramOptions $messageOptions,
        string $endpoint,
        array $expectedBody,
        array $responseContent,
    ) {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => array_merge([
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'is_bot' => true,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
            ], $responseContent),
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody, $endpoint): ResponseInterface {
            $this->assertStringEndsWith($endpoint, $url);
            $this->assertSame($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = self::createTransport($client, 'testChannel');
        $sentMessage = $transport->send(new ChatMessage('testMessage', $messageOptions));

        $this->assertEquals(1, $sentMessage->getMessageId());
        $this->assertSame('telegram://api.telegram.org?channel=testChannel', $sentMessage->getTransport());
    }

    /**
     * @return array<array<string, array{messageOptions: TelegramOptions, endpoint: string, fileOption: string, expectedParameters: array<mixed>, responseContent: array<mixed>}>>
     */
    public static function sendFileByUploadProvider(): array
    {
        return [
            'photo' => [
                'messageOptions' => (new TelegramOptions())->uploadPhoto(self::FIXTURE_FILE)->hasSpoiler(true)->replyMarkup(new ForceReply(true)),
                'endpoint' => 'sendPhoto',
                'fileOption' => 'photo',
                'expectedParameters' => [
                    'has_spoiler' => true,
                    'reply_markup' => '{"force_reply":true,"selective":false}',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'photo' => self::FIXTURE_FILE,
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'photo' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'width' => 90,
                        'height' => 51,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'video' => [
                'messageOptions' => (new TelegramOptions())->uploadVideo(self::FIXTURE_FILE),
                'endpoint' => 'sendVideo',
                'fileOption' => 'video',
                'expectedParameters' => [
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'video' => self::FIXTURE_FILE,
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'video' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'animation' => [
                'messageOptions' => (new TelegramOptions())->uploadAnimation(self::FIXTURE_FILE),
                'endpoint' => 'sendAnimation',
                'fileOption' => 'animation',
                'expectedParameters' => [
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'animation' => self::FIXTURE_FILE,
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'animation' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'audio' => [
                'messageOptions' => (new TelegramOptions())->uploadAudio(self::FIXTURE_FILE),
                'endpoint' => 'sendAudio',
                'fileOption' => 'audio',
                'expectedParameters' => [
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'audio' => self::FIXTURE_FILE,
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'audio' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'document' => [
                'messageOptions' => (new TelegramOptions())->uploadDocument(self::FIXTURE_FILE),
                'endpoint' => 'sendDocument',
                'fileOption' => 'document',
                'expectedParameters' => [
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'document' => self::FIXTURE_FILE,
                    'caption' => 'testMessage',
                ],
                'responseContent' => [
                    'document' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'file_name' => 'document.odt',
                        'mime_type' => 'application/vnd.oasis.opendocument.text',
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'sticker' => [
                'messageOptions' => (new TelegramOptions())->uploadSticker(self::FIXTURE_FILE, '🤖'),
                'endpoint' => 'sendSticker',
                'fileOption' => 'sticker',
                'expectedParameters' => [
                    'emoji' => '🤖',
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'sticker' => self::FIXTURE_FILE,
                ],
                'responseContent' => [
                    'sticker' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'type' => 'regular',
                        'width' => 100,
                        'height' => 110,
                        'is_animated' => false,
                        'is_video' => false,
                        'emoji' => '🤖',
                    ],
                    'caption' => 'testMessage',
                ],
            ],
            'sticker-without-emoji' => [
                'messageOptions' => (new TelegramOptions())->uploadSticker(self::FIXTURE_FILE),
                'endpoint' => 'sendSticker',
                'fileOption' => 'sticker',
                'expectedParameters' => [
                    'chat_id' => 'testChannel',
                    'parse_mode' => 'MarkdownV2',
                    'sticker' => self::FIXTURE_FILE,
                ],
                'responseContent' => [
                    'sticker' => [
                        'file_id' => 'ABCDEF',
                        'file_unique_id' => 'ABCDEF1',
                        'file_size' => 1378,
                        'type' => 'regular',
                        'width' => 100,
                        'height' => 110,
                        'is_animated' => false,
                        'is_video' => false,
                    ],
                    'caption' => 'testMessage',
                ],
            ],
        ];
    }

    #[DataProvider('sendFileByUploadProvider')]
    #[RequiresPhpExtension('fileinfo')]
    public function testSendFileByUploadWithOptions(
        TelegramOptions $messageOptions,
        string $endpoint,
        string $fileOption,
        array $expectedParameters,
        array $responseContent,
    ) {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => array_merge([
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'is_bot' => true,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
            ], $responseContent),
        ]);

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedParameters, $fileOption, $endpoint): ResponseInterface {
            $this->assertStringEndsWith($endpoint, $url);
            $this->assertSame(1, preg_match('/^Content-Type: multipart\/form-data; boundary=(?<boundary>.+)$/', $options['normalized_headers']['content-type'][0], $matches));

            $expectedBody = '';
            foreach ($expectedParameters as $key => $value) {
                if (\is_bool($value)) {
                    if (!$value) {
                        continue;
                    }
                    $value = 1;
                }
                if ($key === $fileOption) {
                    $expectedBody .= <<<BODY
                        --{$matches['boundary']}
                        Content-Disposition: form-data; name="$key"; filename="image.png"
                        Content-Type: image/png

                        %s

                        BODY;
                    continue;
                }
                $expectedBody .= <<<BODY
                    --{$matches['boundary']}
                    Content-Disposition: form-data; name="$key"

                    $value

                    BODY;
            }
            $expectedBody .= <<<BODY
                --{$matches['boundary']}--

                BODY;
            $expectedBody = str_replace("\n", "\r\n", $expectedBody);
            $expectedBody = \sprintf($expectedBody, file_get_contents(self::FIXTURE_FILE));

            $body = '';
            do {
                $body .= $chunk = $options['body']();
            } while ('' !== $chunk);
            $this->assertSame($expectedBody, $body);

            return $response;
        });

        $transport = self::createTransport($client, 'testChannel');
        $sentMessage = $transport->send(new ChatMessage('testMessage', $messageOptions));

        $this->assertEquals(1, $sentMessage->getMessageId());
        $this->assertSame('telegram://api.telegram.org?channel=testChannel', $sentMessage->getTransport());
    }

    public function testSendLocationWithOptions()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => [
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'is_bot' => true,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
                'location' => [
                    'latitude' => 48.8566,
                    'longitude' => 2.3522,
                ],
            ],
        ]);

        $expectedBody = [
            'latitude' => 48.8566,
            'longitude' => 2.3522,
            'chat_id' => 'testChannel',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody): ResponseInterface {
            $this->assertStringEndsWith('/sendLocation', $url);
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = self::createTransport($client, 'testChannel');

        $messageOptions = (new TelegramOptions())
            ->location(48.8566, 2.3522)
        ;

        $sentMessage = $transport->send(new ChatMessage('', $messageOptions));

        $this->assertEquals(1, $sentMessage->getMessageId());
        $this->assertSame('telegram://api.telegram.org?channel=testChannel', $sentMessage->getTransport());
    }

    public function testSendLocationOnTheZeroMeridianAndTheEquator()
    {
        $expectedBody = [
            'latitude' => 0.0,
            'longitude' => 0.0,
            'chat_id' => 'testChannel',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($expectedBody): ResponseInterface {
            $this->assertStringEndsWith('/sendLocation', $url);
            $this->assertEquals($expectedBody, json_decode($options['body'], true));

            return new JsonMockResponse(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        $transport = self::createTransport($client, 'testChannel');

        $sentMessage = $transport->send(new ChatMessage('', (new TelegramOptions())->location(0.0, 0.0)));

        $this->assertEquals(1, $sentMessage->getMessageId());
    }

    public function testSendVenueOnTheZeroMeridian()
    {
        $expectedBody = [
            'latitude' => 51.4769,
            'longitude' => 0.0,
            'title' => 'Royal Observatory',
            'address' => 'Greenwich',
            'chat_id' => 'testChannel',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($expectedBody): ResponseInterface {
            $this->assertStringEndsWith('/sendVenue', $url);
            $this->assertEquals($expectedBody, json_decode($options['body'], true));

            return new JsonMockResponse(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        $transport = self::createTransport($client, 'testChannel');

        $sentMessage = $transport->send(new ChatMessage('', (new TelegramOptions())->venue(51.4769, 0.0, 'Royal Observatory', 'Greenwich')));

        $this->assertEquals(1, $sentMessage->getMessageId());
    }

    public function testSendMessageWithZeroAsText()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertStringEndsWith('/sendMessage', $url);
            $this->assertSame('0', json_decode($options['body'], true)['text'] ?? null);

            return new JsonMockResponse(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        $transport = self::createTransport($client, 'testChannel');

        $sentMessage = $transport->send(new ChatMessage('0'));

        $this->assertEquals(1, $sentMessage->getMessageId());
    }

    public function testSendPhotoWithZeroAsCaption()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options = []): ResponseInterface {
            $this->assertStringEndsWith('/sendPhoto', $url);
            $this->assertSame('0', json_decode($options['body'], true)['caption'] ?? null);

            return new JsonMockResponse(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        $transport = self::createTransport($client, 'testChannel');

        $sentMessage = $transport->send(new ChatMessage('0', (new TelegramOptions())->photo('https://example.com/photo.png')));

        $this->assertEquals(1, $sentMessage->getMessageId());
    }

    public function testSendMessageKeepsZeroAndFalseOptions()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options = []): ResponseInterface {
            $body = json_decode($options['body'], true);
            $this->assertSame(0, $body['message_thread_id'] ?? null);
            $this->assertFalse($body['disable_notification'] ?? null);

            return new JsonMockResponse(['ok' => true, 'result' => ['message_id' => 1]]);
        });

        $transport = self::createTransport($client, 'testChannel');

        $sentMessage = $transport->send(new ChatMessage('hello', (new TelegramOptions())->messageThreadId(0)->disableNotification(false)));

        $this->assertEquals(1, $sentMessage->getMessageId());
    }

    public function testSendVenueWithOptions()
    {
        $response = new JsonMockResponse([
            'ok' => true,
            'result' => [
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'is_bot' => true,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
                'location' => [
                    'latitude' => 48.8566,
                    'longitude' => 2.3522,
                ],
                'venue' => [
                    'location' => [
                        'latitude' => 48.8566,
                        'longitude' => 2.3522,
                    ],
                    'title' => 'Center of Paris',
                    'address' => 'France, Paris',
                ],
            ],
        ]);

        $expectedBody = [
            'latitude' => 48.8566,
            'longitude' => 2.3522,
            'title' => 'Center of Paris',
            'address' => 'France, Paris',
            'chat_id' => 'testChannel',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody): ResponseInterface {
            $this->assertStringEndsWith('/sendVenue', $url);
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = self::createTransport($client, 'testChannel');

        $messageOptions = (new TelegramOptions())
            ->venue(48.8566, 2.3522, 'Center of Paris', 'France, Paris')
        ;

        $sentMessage = $transport->send(new ChatMessage('', $messageOptions));

        $this->assertEquals(1, $sentMessage->getMessageId());
        $this->assertSame('telegram://api.telegram.org?channel=testChannel', $sentMessage->getTransport());
    }

    public function testSendContactWithOptions()
    {
        $vCard = <<<V_CARD
            BEGIN:VCARD
            VERSION:3.0
            N:Doe;John;;;
            FN:John Doe
            EMAIL;type=INTERNET;type=WORK;type=pref:johnDoe@example.org
            TEL;type=WORK;type=pref:+330186657200
            END:VCARD
            V_CARD;

        $response = new JsonMockResponse([
            'ok' => true,
            'result' => [
                'message_id' => 1,
                'from' => [
                    'id' => 12345678,
                    'is_bot' => true,
                    'first_name' => 'YourBot',
                    'username' => 'YourBot',
                ],
                'chat' => [
                    'id' => 1234567890,
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'username' => 'JohnDoe',
                    'type' => 'private',
                ],
                'date' => 1459958199,
                'contact' => [
                    'phone_number' => '+330186657200',
                    'first_name' => 'John',
                    'last_name' => 'Doe',
                    'vcard' => $vCard,
                    'user_id' => 1234567891,
                ],
            ],
        ]);

        $expectedBody = [
            'phone_number' => '+330186657200',
            'first_name' => 'John',
            'last_name' => 'Doe',
            'vcard' => $vCard,
            'chat_id' => 'testChannel',
            'parse_mode' => 'MarkdownV2',
        ];

        $client = new MockHttpClient(function (string $method, string $url, array $options = []) use ($response, $expectedBody): ResponseInterface {
            $this->assertStringEndsWith('/sendContact', $url);
            $this->assertEqualsCanonicalizing($expectedBody, json_decode($options['body'], true));

            return $response;
        });

        $transport = self::createTransport($client, 'testChannel');

        $messageOptions = (new TelegramOptions())
            ->contact('+330186657200', 'John', 'Doe', $vCard)
        ;

        $sentMessage = $transport->send(new ChatMessage('', $messageOptions));

        $this->assertEquals(1, $sentMessage->getMessageId());
        $this->assertSame('telegram://api.telegram.org?channel=testChannel', $sentMessage->getTransport());
    }

    /**
     * @return array<string, array<int, TelegramOptions>>
     */
    public static function exclusiveOptionsDataProvider(): array
    {
        return [
            'edit and answerCallbackQuery' => [(new TelegramOptions())->edit(1)->answerCallbackQuery('')],
            'edit and location' => [(new TelegramOptions())->edit(1)->location(48.8566, 2.3522)],
            'edit and sticker' => [(new TelegramOptions())->edit(1)->sticker('')],
            'edit and two media' => [(new TelegramOptions())->edit(1)->photo('')->video('')],
            'answerCallbackQuery' => [(new TelegramOptions())->answerCallbackQuery('')->video('')],
            'photo' => [(new TelegramOptions())->photo('')->video('')],
            'location' => [(new TelegramOptions())->location(48.8566, 2.3522)->video('')],
            'audio' => [(new TelegramOptions())->audio('')->video('')],
            'document' => [(new TelegramOptions())->document('')->video('')],
            'video' => [(new TelegramOptions())->video('')->animation('')],
            'animation' => [(new TelegramOptions())->animation('')->video('')],
            'venue' => [(new TelegramOptions())->venue(48.8566, 2.3522, '', '')->video('')],
            'contact' => [(new TelegramOptions())->contact('', '')->video('')],
            'sticker' => [(new TelegramOptions())->sticker('')->video('')],
            'uploadPhoto' => [(new TelegramOptions())->uploadPhoto(self::FIXTURE_FILE)->video('')],
            'uploadAudio' => [(new TelegramOptions())->uploadAudio(self::FIXTURE_FILE)->video('')],
            'uploadDocument' => [(new TelegramOptions())->uploadDocument(self::FIXTURE_FILE)->video('')],
            'uploadVideo' => [(new TelegramOptions())->uploadVideo(self::FIXTURE_FILE)->animation('')],
            'uploadAnimation' => [(new TelegramOptions())->uploadAnimation(self::FIXTURE_FILE)->video('')],
            'uploadSticker' => [(new TelegramOptions())->uploadSticker(self::FIXTURE_FILE)->video('')],
        ];
    }

    #[DataProvider('exclusiveOptionsDataProvider')]
    public function testUsingMultipleExclusiveOptionsWillProvideExceptions(TelegramOptions $messageOptions)
    {
        $client = new MockHttpClient(static function (string $method, string $url, array $options = []): ResponseInterface {
            self::fail('Telegram API should not be called');
        });
        $transport = self::createTransport($client, 'testChannel');

        $this->expectException(MultipleExclusiveOptionsUsedException::class);
        $transport->send(new ChatMessage('', $messageOptions));
    }

    #[DataProvider('sendFailureProvider')]
    public function testSendFailureDoesNotExposeCredentials($response)
    {
        $transport = new TelegramTransport('secretToken', 'testChannel', new MockHttpClient($response));

        try {
            $transport->send(new ChatMessage('testMessage'));
            $this->fail('The transport should have thrown.');
        } catch (TransportException $e) {
            do {
                $this->assertStringNotContainsString('secretToken', $e->getMessage());
            } while ($e = $e->getPrevious());
        }
    }

    public static function sendFailureProvider(): iterable
    {
        yield 'unreachable server' => [static fn (string $method, string $url): MockResponse => new MockResponse('', ['error' => \sprintf('Could not resolve host for "%s".', $url)])];
        yield 'HTML error page' => [new MockResponse('<html>Bad Gateway</html>', ['http_code' => 502])];
        yield 'empty error body' => [new MockResponse('', ['http_code' => 502])];
        yield 'error body read failure' => [new MockResponse((static function () { yield ''; })(), ['http_code' => 502])];
        yield 'HTML success page' => [new MockResponse('<html>OK</html>', ['http_code' => 200])];
        yield 'success body read failure' => [new MockResponse((static function () { yield ''; })(), ['http_code' => 200])];
    }
}
