<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Azure\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mailer\Bridge\Azure\Transport\AzureApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class AzureApiTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(AzureApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): array
    {
        return [
            [
                new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME'),
                'azure+api://ACS_RESOURCE_NAME.communication.azure.com',
            ],
            [
                (new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME'))->setHost('example.com')->setPort(99),
                'azure+api://example.com:99',
            ],
            [
                (new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME'))->setHost('example.com')->setPort(443),
                'azure+api://example.com',
            ],
        ];
    }

    public function testCustomHeader()
    {
        $email = new Email();
        $email->getHeaders()->addTextHeader('foo', 'bar');
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME');
        $method = new \ReflectionMethod(AzureApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('headers', $payload);
        $this->assertArrayHasKey('foo', $payload['headers']);
        $this->assertEquals('bar', $payload['headers']['foo']);
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://my-acs-resource.communication.azure.com/emails:send?api-version=2023-03-31', $url);

            $body = json_decode($options['body'], true);

            $message = $body['content'];
            $this->assertSame('normal', $body['importance']);
            $this->assertSame('fabpot@symfony.com', $body['senderAddress']);
            $this->assertSame('Saif Eddin', $body['recipients']['to'][0]['displayName']);
            $this->assertSame('saif.gmati@symfony.com', $body['recipients']['to'][0]['address']);
            $this->assertSame('Hello!', $message['subject']);
            $this->assertSame('Hello There!', $message['plainText']);

            $this->assertSame([
                [
                    'name' => 'Hello There!',
                    'contentInBase64' => base64_encode('content'),
                    'contentType' => 'text/plain',
                ],
            ], $body['attachments']);

            return new JsonMockResponse([
                'id' => 'foobar',
            ], [
                'http_code' => 202,
            ]);
        });

        $transport = new AzureApiTransport('KEY', 'my-acs-resource', true, '2023-03-31', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!')
            ->attach('content', 'Hello There!', 'text/plain');

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    #[Group('time-sensitive')]
    public function testRequestIsSignedWithTheCurrentDate()
    {
        ClockMock::withClockMock(1234567890.5);

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame(['x-ms-date: Fri, 13 Feb 2009 23:31:30 GMT'], $options['normalized_headers']['x-ms-date']);
            $this->assertSame(['repeatability-first-sent: Fri, 13 Feb 2009 23:31:30 GMT'], $options['normalized_headers']['repeatability-first-sent']);

            return new JsonMockResponse(['id' => 'foobar'], ['http_code' => 202]);
        });

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        (new AzureApiTransport('KEY', 'my-acs-resource', true, '2023-03-31', $client))->send($mail);
    }

    public function testInlineAttachment()
    {
        $inlinePart = (new DataPart('image-content', 'image.png', 'image/png'))->asInline();
        $expectedCid = $inlinePart->getContentId();

        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedCid): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertCount(1, $body['attachments']);
            $this->assertSame('image.png', $body['attachments'][0]['name']);
            $this->assertSame($expectedCid, $body['attachments'][0]['contentId']);
            $this->assertArrayNotHasKey('content_id', $body['attachments'][0]);

            return new JsonMockResponse(['id' => 'foobar'], ['http_code' => 202]);
        });

        $transport = new AzureApiTransport('KEY', 'my-acs-resource', false, '2023-03-31', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->html(\sprintf('<img src="cid:%s">', $expectedCid))
            ->addPart($inlinePart);

        $transport->send($mail);
    }

    #[DataProvider('provideInlineAttachmentNames')]
    public function testInlineAttachmentWithoutContentId(?string $name, string $expectedContentId)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedContentId): ResponseInterface {
            $body = json_decode($options['body'], true);

            $this->assertMatchesRegularExpression($expectedContentId, $body['attachments'][0]['contentId']);

            return new JsonMockResponse(['id' => 'foobar'], ['http_code' => 202]);
        });

        $transport = new AzureApiTransport('KEY', 'my-acs-resource', false, '2023-03-31', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('bob@symfony.com', 'Bob'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->html('<img src="cid:'.$name.'">')
            ->embed('content', $name, 'image/png');

        $transport->send($mail);
    }

    public function testSendThrowsForErrorResponseWithoutErrorDetails()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(['error' => 'Internal Server Error'], [
            'http_code' => 500,
        ]));
        $transport = new AzureApiTransport('KEY', 'my-acs-resource', false, '2023-03-31', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: {"error":"Internal Server Error"} (code 500).');
        $transport->send($mail);
    }

    public static function provideInlineAttachmentNames(): iterable
    {
        yield 'word' => ['logo', '/^logo$/D'];
        yield 'file name' => ['my-logo.min-2.png', '/^my-logo\.min-2\.png$/D'];
        yield 'name with an at sign' => ['logo@2x-dark.min-2.png', '/^logo@2x-dark\.min-2\.png$/D'];
        yield 'no name' => [null, '/^[0-9a-f]{32}@symfony$/D'];
        yield 'name with a space' => ['my logo.png', '/^[0-9a-f]{32}@symfony$/D'];
        yield 'name with a trailing line feed' => ["logo.png\n", '/^[0-9a-f]{32}@symfony$/D'];
        yield 'name with consecutive dots' => ['logo..png', '/^[0-9a-f]{32}@symfony$/D'];
    }

    public function testTagAndMetadataHeaders()
    {
        $email = new Email();
        $email->getHeaders()->add(new TagHeader('category-one'));
        $email->getHeaders()->add(new MetadataHeader('Color', 'blue'));
        $email->getHeaders()->add(new MetadataHeader('Client-ID', '12345'));
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME');
        $method = new \ReflectionMethod(AzureApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('headers', $payload);
        $this->assertArrayHasKey('X-Tag', $payload['headers']);
        $this->assertArrayHasKey('X-Metadata-Color', $payload['headers']);
        $this->assertArrayHasKey('X-Metadata-Client-ID', $payload['headers']);

        $this->assertCount(3, $payload['headers']);

        $this->assertSame('category-one', $payload['headers']['X-Tag']);
        $this->assertSame('blue', $payload['headers']['X-Metadata-Color']);
        $this->assertSame('12345', $payload['headers']['X-Metadata-Client-ID']);
    }

    public function testNamesEqualToZero()
    {
        $email = (new Email())->from(new Address('foo@example.com', '0'))->to(new Address('bar@example.com', '0'))->text('foo');

        $method = new \ReflectionMethod(AzureApiTransport::class, 'getPayload');
        $payload = $method->invoke(new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME'), $email, Envelope::create($email));

        $this->assertSame([['address' => 'bar@example.com', 'displayName' => '0']], $payload['recipients']['to']);
    }

    public function testItDoesNotAllowToAddResourceNameWithDot()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Resource name must not end with a dot "."');

        new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME.');
    }

    public function testTrackingHeaderOverridesDefaultTrackingAndIsNotForwarded()
    {
        $transport = new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME', true);
        $method = new \ReflectionMethod(AzureApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $enabled = new Email();
        $enabled->getHeaders()->add(new TrackingHeader(opens: true, clicks: true));
        $enabledPayload = $method->invoke($transport, $enabled, $envelope);
        $this->assertFalse($enabledPayload['userEngagementTrackingDisabled']);
        $this->assertNull($enabledPayload['headers']);

        $disabled = new Email();
        $disabled->getHeaders()->add(new TrackingHeader(opens: false, clicks: false));
        $disabledPayload = $method->invoke($transport, $disabled, $envelope);
        $this->assertTrue($disabledPayload['userEngagementTrackingDisabled']);
        $this->assertNull($disabledPayload['headers']);
    }

    public function testTrackingHeaderDisablesCombinedFlagWhenEitherAspectIsFalse()
    {
        $transport = new AzureApiTransport('KEY', 'ACS_RESOURCE_NAME', false);
        $method = new \ReflectionMethod(AzureApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $email = new Email();
        $email->getHeaders()->add(new TrackingHeader(opens: true, clicks: false));
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertTrue($payload['userEngagementTrackingDisabled']);
    }
}
