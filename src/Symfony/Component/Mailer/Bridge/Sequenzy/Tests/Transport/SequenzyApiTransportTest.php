<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sequenzy\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Sequenzy\Transport\SequenzyApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class SequenzyApiTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(SequenzyApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): iterable
    {
        yield [
            new SequenzyApiTransport('KEY'),
            'sequenzy+api://api.sequenzy.com',
        ];

        yield [
            (new SequenzyApiTransport('KEY'))->setHost('api.custom.example'),
            'sequenzy+api://api.custom.example',
        ];

        yield [
            (new SequenzyApiTransport('KEY'))->setHost('example.com')->setPort(8080),
            'sequenzy+api://example.com:8080',
        ];
    }

    public function testSend()
    {
        $email = (new Email())
            ->from(new Address('foo@example.com', 'Ms. Foo Bar'))
            ->to(new Address('bar@example.com', 'Mr. Recipient'))
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->replyTo(new Address('reply@example.com', 'Ms. Reply'), 'other@example.com')
            ->subject('An email')
            ->text('Test email body')
            ->html('<html lang="en"><body><p>Test email body</p></body></html>');
        $email->getHeaders()->addTextHeader('List-Unsubscribe', '<https://example.com/unsubscribe>');
        $email->getHeaders()->addTextHeader('X-Custom-Header', 'custom-value');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.sequenzy.com/api/v1/transactional/send', $url);
            $this->assertContains('Accept: application/json', $options['headers']);
            $this->assertContains('Authorization: Bearer KEY', $options['headers']);

            $this->assertSame([
                'from' => '"Ms. Foo Bar" <foo@example.com>',
                'to' => ['bar@example.com'],
                'cc' => ['cc@example.com'],
                'bcc' => ['bcc@example.com'],
                'replyTo' => '"Ms. Reply" <reply@example.com>',
                'subject' => 'An email',
                'body' => '<html lang="en"><body><p>Test email body</p></body></html>',
                'headers' => [
                    'List-Unsubscribe' => '<https://example.com/unsubscribe>',
                    'X-Custom-Header' => 'custom-value',
                ],
            ], json_decode($options['body'], true));

            return new JsonMockResponse([
                'success' => true,
                'emailSendId' => 'send_1234',
                'emailType' => 'transactional',
            ]);
        });

        $sentMessage = (new SequenzyApiTransport('KEY', $client))->send($email);

        $this->assertSame('send_1234', $sentMessage->getMessageId());
    }

    public function testSendAcceptsCreated()
    {
        $client = new MockHttpClient(new JsonMockResponse(['success' => true, 'emailSendId' => 'send_5678'], ['http_code' => 201]));

        $sentMessage = (new SequenzyApiTransport('KEY', $client))->send((new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>'));

        $this->assertSame('send_5678', $sentMessage->getMessageId());
    }

    public function testSendTextOnlyFallsBackToEscapedPreHtml()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Plain text')
            ->text("Hello <world> & \"friends\" 'test'\nLine 2");

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame("<pre>Hello &lt;world&gt; &amp; &quot;friends&quot; &#039;test&#039;\nLine 2</pre>", $body['body']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_text']);
        });

        $sentMessage = (new SequenzyApiTransport('KEY', $client))->send($email);

        $this->assertSame('send_text', $sentMessage->getMessageId());
    }

    public function testSendWithAttachmentAndInlineImage()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<html lang="en"><body><img src="cid:logo"></body></html>')
            ->addPart(new DataPart('some text', 'notes.txt', 'text/plain'))
            ->addPart((new DataPart('image-bytes', 'logo', 'image/png'))->asInline());

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame([
                [
                    'filename' => 'notes.txt',
                    'content' => base64_encode('some text'),
                    'contentType' => 'text/plain',
                ],
                [
                    'filename' => 'logo',
                    'content' => base64_encode('image-bytes'),
                    'contentType' => 'image/png',
                    'contentId' => 'logo',
                ],
            ], $body['attachments']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    #[DataProvider('getMailsWithEmbeddedImages')]
    public function testSendGivesAnInlineImageTheCidTheHtmlRefersTo(Email $email, string $expectedCid, bool $buildBodyFirst)
    {
        if ($buildBodyFirst) {
            $email->getBody();
        }

        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedCid): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertCount(1, $body['attachments']);
            $this->assertSame($expectedCid, $body['attachments'][0]['contentId']);
            $this->assertMatchesRegularExpression('/\bcid:'.preg_quote($expectedCid, '/').'["\s>]/', $body['body']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    public static function getMailsWithEmbeddedImages(): iterable
    {
        $base = static fn (string $html): Email => (new Email())->from('foo@example.com')->to('bar@example.com')->subject('An email')->html($html);

        foreach ([false, true] as $buildBodyFirst) {
            $when = $buildBodyFirst ? ', body built first' : '';

            yield 'embed() by name'.$when => [$base('<img src="cid:logo.png">')->embed('bytes', 'logo.png', 'image/png'), 'logo.png', $buildBodyFirst];

            yield 'attach() that the HTML refers to'.$when => [$base('<img src="cid:logo.png">')->attach('bytes', 'logo.png', 'image/png'), 'logo.png', $buildBodyFirst];

            yield 'an explicit content id the HTML refers to'.$when => [
                $base('<img src="cid:logo@example.com">')->addPart((new DataPart('bytes', 'logo.png', 'image/png'))->setContentId('logo@example.com')->asInline()),
                'logo@example.com',
                $buildBodyFirst,
            ];

            yield 'an explicit content id, the HTML refers to the name'.$when => [
                $base('<img src="cid:logo.png">')->addPart((new DataPart('bytes', 'logo.png', 'image/png'))->setContentId('logo@example.com')->asInline()),
                'logo.png',
                $buildBodyFirst,
            ];
        }
    }

    public function testSendNamesAnAttachmentThatHasNoName()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>')
            ->addPart(new DataPart('some text', null, 'text/plain'));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame('attachment', $body['attachments'][0]['filename']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    public function testSendKeepsAnAttachmentThatTheHtmlDoesNotReferTo()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p><img src="cid:logo.png"></p>')
            ->attach('notes', 'logo', 'text/plain');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertArrayNotHasKey('contentId', $body['attachments'][0]);
            $this->assertSame('logo', $body['attachments'][0]['filename']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    public function testSendWithTrackingHeader()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>');
        $email->getHeaders()->add(new TrackingHeader(false, true));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame(['openTracking' => false, 'clickTracking' => true], $body['trackingSettings']);
            $this->assertArrayNotHasKey('headers', $body);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    #[DataProvider('getPartialTrackingHeaders')]
    public function testTrackingHeaderControlsOpensAndClicksIndependently(TrackingHeader $header, array $expected)
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>');
        $email->getHeaders()->add($header);

        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expected): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame($expected, $body['trackingSettings']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    public static function getPartialTrackingHeaders(): iterable
    {
        yield 'opens only' => [new TrackingHeader(false), ['openTracking' => false]];
        yield 'clicks only' => [new TrackingHeader(null, false), ['clickTracking' => false]];
    }

    public function testSendGivesEachHeaderOnOneLine()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>');
        $email->getHeaders()->addTextHeader('X-Multiline', "line 1\r\nline 2");
        $email->getHeaders()->addParameterizedHeader('X-Parameterized', 'value', ['name' => str_repeat('a long parameter ', 10)]);

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame(['X-Multiline', 'X-Parameterized'], array_keys($body['headers']));
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $body['headers']['X-Multiline']);
            $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $body['headers']['X-Parameterized']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    public function testPlainTextTrackingHeaderIsResolved()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>');
        $email->getHeaders()->addTextHeader(TrackingHeader::NAME, 'opens=false; clicks=false');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame(['openTracking' => false, 'clickTracking' => false], $body['trackingSettings']);
            $this->assertArrayNotHasKey('headers', $body);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    public function testSendLeavesTrackingToAccountDefaultsWithoutTheHeader()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertArrayNotHasKey('trackingSettings', $body);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    public function testSendWithCustomEnvelope()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame('sender@example.com', $body['from']);
            $this->assertSame(['envelope@example.com'], $body['to']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        $envelope = new Envelope(new Address('sender@example.com'), [new Address('envelope@example.com')]);

        (new SequenzyApiTransport('KEY', $client))->send($email, $envelope);
    }

    public function testSendWithSeveralRecipients()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to(new Address('one@example.com', 'One'), new Address('two@example.com', 'Two'))
            ->cc(new Address('cc1@example.com', 'CC One'), 'cc2@example.com')
            ->bcc('bcc1@example.com', 'bcc2@example.com')
            ->subject('An email')
            ->html('<p>Hello</p>');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame(['one@example.com', 'two@example.com'], $body['to']);
            $this->assertSame(['cc1@example.com', 'cc2@example.com'], $body['cc']);
            $this->assertSame(['bcc1@example.com', 'bcc2@example.com'], $body['bcc']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    #[DataProvider('getStreamedBodies')]
    public function testSendReadsBodiesGivenAsStreams(string $kind, bool $atTheEnd, string $content, string $expectedBody)
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $content);
        if (!$atTheEnd) {
            rewind($stream);
        }

        $email = (new Email())->from('foo@example.com')->to('bar@example.com')->subject('An email');
        $email->{$kind}($stream);

        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedBody): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertSame($expectedBody, $body['body']);

            return new JsonMockResponse(['success' => true, 'emailSendId' => 'send_1234']);
        });

        (new SequenzyApiTransport('KEY', $client))->send($email);
    }

    public static function getStreamedBodies(): iterable
    {
        yield 'html' => ['html', false, '<p>Streamed ÄÖÜ body</p>', '<p>Streamed ÄÖÜ body</p>'];
        yield 'html read to EOF' => ['html', true, '<p>Streamed ÄÖÜ body</p>', '<p>Streamed ÄÖÜ body</p>'];
        yield 'text' => ['text', false, 'Streamed <text>', '<pre>Streamed &lt;text&gt;</pre>'];
        yield 'text read to EOF' => ['text', true, 'Streamed <text>', '<pre>Streamed &lt;text&gt;</pre>'];
        yield 'text "0"' => ['text', false, '0', '<pre>0</pre>'];
        yield 'html "0"' => ['html', false, '0', '0'];
    }

    public function testSendThrowsWhenTheServerCannotBeReached()
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'connection refused']));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Could not reach the remote Sequenzy server.');

        (new SequenzyApiTransport('KEY', $client))->send((new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->text('Test email body'));
    }

    #[DataProvider('getErrorResponses')]
    public function testSendThrowsForErrorResponse(ResponseInterface $response, string $expectedMessage)
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('An email')
            ->text('Test email body');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage($expectedMessage);

        (new SequenzyApiTransport('KEY', new MockHttpClient($response)))->send($email);
    }

    public static function getErrorResponses(): iterable
    {
        yield 'error with code' => [
            new JsonMockResponse(['success' => false, 'error' => 'Custom sending domain required', 'code' => 'CUSTOM_SENDING_DOMAIN_REQUIRED'], ['http_code' => 400]),
            'Unable to send an email: Custom sending domain required [CUSTOM_SENDING_DOMAIN_REQUIRED] (code 400).',
        ];

        yield 'error without code' => [
            new JsonMockResponse(['success' => false, 'error' => 'Unauthorized'], ['http_code' => 401]),
            'Unable to send an email: Unauthorized (code 401).',
        ];

        yield '200 with success false' => [
            new JsonMockResponse(['success' => false, 'error' => 'Rejected by policy'], ['http_code' => 200]),
            'Unable to send an email: Rejected by policy (code 200).',
        ];

        yield '200 with success false and an emailSendId' => [
            new JsonMockResponse(['success' => false, 'emailSendId' => 'send_1234', 'error' => 'Rejected by policy'], ['http_code' => 200]),
            'Unable to send an email: Rejected by policy (code 200).',
        ];

        yield '200 without emailSendId' => [
            new JsonMockResponse(['success' => true], ['http_code' => 200]),
            'Unable to send an email: {"success":true} (code 200).',
        ];

        yield '200 with empty emailSendId' => [
            new JsonMockResponse(['success' => true, 'emailSendId' => ''], ['http_code' => 200]),
            'Unable to send an email: {"success":true,"emailSendId":""} (code 200).',
        ];

        yield 'unknown JSON' => [
            new JsonMockResponse(['unexpected' => true], ['http_code' => 500]),
            'Unable to send an email: {"unexpected":true} (code 500).',
        ];

        yield 'not JSON' => [
            new MockResponse('Bad Gateway', ['http_code' => 502]),
            'Unable to send an email: Bad Gateway (code 502).',
        ];
    }
}
