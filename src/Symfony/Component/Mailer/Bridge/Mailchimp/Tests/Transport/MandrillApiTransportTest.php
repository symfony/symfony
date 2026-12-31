<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailchimp\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mailer\Bridge\Mailchimp\Transport\MandrillApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class MandrillApiTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(MandrillApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData()
    {
        return [
            [
                new MandrillApiTransport('KEY'),
                'mandrill+api://mandrillapp.com',
            ],
            [
                (new MandrillApiTransport('KEY'))->setHost('example.com'),
                'mandrill+api://example.com',
            ],
            [
                (new MandrillApiTransport('KEY'))->setHost('example.com')->setPort(99),
                'mandrill+api://example.com:99',
            ],
        ];
    }

    public function testCustomHeader()
    {
        $email = new Email();
        $email->getHeaders()->addTextHeader('foo', 'bar');
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('message', $payload);
        $this->assertArrayHasKey('headers', $payload['message']);
        $this->assertCount(1, $payload['message']['headers']);
        $this->assertEquals('bar', $payload['message']['headers']['foo']);
    }

    public function testSubaccountHeaderIsAddedToPayload()
    {
        $email = new Email();
        $email->getHeaders()->addTextHeader('X-MC-Subaccount', 'foo-bar');
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('subaccount', $payload['message']);
        $this->assertEquals('foo-bar', $payload['message']['subaccount']);
        $this->assertArrayNotHasKey('headers', $payload['message']);
    }

    public function testReturnPathDomainHeaderIsAddedToPayload()
    {
        $email = new Email();
        $email->getHeaders()->addTextHeader('X-MC-ReturnPathDomain', 'foo-bar');
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('return_path_domain', $payload['message']);
        $this->assertEquals('foo-bar', $payload['message']['return_path_domain']);
        $this->assertArrayNotHasKey('headers', $payload['message']);
    }

    public function testRecipientsOfAnEnvelopeKeepTheirType()
    {
        $email = (new Email())
            ->to('alice@example.com', 'bob@example.com')
            ->cc('carol@example.com')
            ->bcc('dave@example.com', 'bob@example.com');
        $envelope = new Envelope(new Address('bounces@example.com'), [new Address('dave@example.com'), new Address('carol@example.com'), new Address('bob@example.com'), new Address('alice@example.com')]);

        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame([
            ['email' => 'dave@example.com', 'type' => 'bcc'],
            ['email' => 'carol@example.com', 'type' => 'cc'],
            ['email' => 'bob@example.com', 'type' => 'to'],
            ['email' => 'alice@example.com', 'type' => 'to'],
        ], $payload['message']['to']);
    }

    public function testAllRecipientsRejected()
    {
        $transport = new MandrillApiTransport('KEY', new MockHttpClient(new JsonMockResponse([
            ['_id' => 'first', 'status' => 'rejected', 'reject_reason' => 'unsigned'],
            ['_id' => 'second', 'status' => 'invalid'],
        ])));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: Mandrill rejected all recipients (unsigned, invalid).');
        $transport->send((new Email())->from('a@example.org')->to('b@example.org', 'c@example.org')->text('Alert'));
    }

    #[TestWith([['status' => 'queued']])]
    #[TestWith([['status' => 'rejected', 'reject_reason' => 'hard-bounce']])]
    #[TestWith([['status' => 'rejected', 'reject_reason' => 'soft-bounce']])]
    #[TestWith([['status' => 'rejected', 'reject_reason' => 'spam']])]
    #[TestWith([['status' => 'rejected', 'reject_reason' => 'unsub']])]
    #[TestWith([['status' => 'rejected', 'reject_reason' => 'custom']])]
    public function testPartialDeliveriesAndDenylistedRecipientsDoNotTriggerFailover(array $second)
    {
        $transport = new MandrillApiTransport('KEY', new MockHttpClient(new JsonMockResponse([
            ['_id' => 'first', 'status' => 'invalid'],
            ['_id' => 'second'] + $second,
        ])));

        $this->assertNotNull($transport->send((new Email())->from('a@example.org')->to('b@example.org', 'c@example.org')->text('Alert')));
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://mandrillapp.com/api/1.0/messages/send.json', $url);

            $body = json_decode($options['body'], true);
            $message = $body['message'];
            $this->assertSame('KEY', $body['key']);
            $this->assertSame('Fabien', $message['from_name']);
            $this->assertSame('fabpot@symfony.com', $message['from_email']);
            $this->assertSame('Saif Eddin', $message['to'][0]['name']);
            $this->assertSame('saif.gmati@symfony.com', $message['to'][0]['email']);
            $this->assertSame('Hello!', $message['subject']);
            $this->assertSame('Hello There!', $message['text']);

            return new JsonMockResponse([['_id' => 'foobar']], [
                'http_code' => 200,
            ]);
        });

        $transport = new MandrillApiTransport('KEY', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testSendRemoteTemplate()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://mandrillapp.com/api/1.0/messages/send-template.json', $url);

            $body = json_decode($options['body'], true);
            $this->assertSame('welcome', $body['template_name']);
            $this->assertSame([], $body['template_content']);
            $this->assertSame([['name' => 'firstName', 'content' => 'Fabien']], $body['message']['global_merge_vars']);
            $this->assertArrayNotHasKey('subject', $body['message']);
            $this->assertNull($body['message']['html']);
            $this->assertNull($body['message']['text']);

            return new JsonMockResponse([['_id' => 'foobar']], [
                'http_code' => 200,
            ]);
        });

        $transport = new MandrillApiTransport('KEY', $client);

        $mail = (new RemoteTemplateEmail())
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->template('welcome', ['firstName' => 'Fabien']);

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testRemoteTemplateWithSubject()
    {
        $email = (new RemoteTemplateEmail())
            ->subject('Hello!')
            ->template('welcome');
        $envelope = new Envelope(new Address('fabpot@symfony.com', 'Fabien'), [new Address('saif.gmati@symfony.com', 'Saif Eddin')]);

        $transport = new MandrillApiTransport('KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('welcome', $payload['template_name']);
        $this->assertSame('Hello!', $payload['message']['subject']);
        $this->assertArrayNotHasKey('global_merge_vars', $payload['message']);
    }

    public function testSendThrowsForErrorResponse()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(['status' => 'error', 'message' => 'i\'m a teapot', 'code' => 418], [
            'http_code' => 418,
        ]));

        $transport = new MandrillApiTransport('KEY', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: i\'m a teapot (code 418).');
        $transport->send($mail);
    }

    public function testSendThrowsForErrorResponseWithoutMessage()
    {
        $client = new MockHttpClient(static fn (string $method, string $url, array $options): ResponseInterface => new JsonMockResponse(['error' => 'Internal Server Error'], [
            'http_code' => 500,
        ]));
        $transport = new MandrillApiTransport('KEY', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: {"error":"Internal Server Error"} (code 500).');
        $transport->send($mail);
    }

    public function testTagAndMetadataHeaders()
    {
        $email = new Email();
        $email->getHeaders()->add(new TagHeader('password-reset'));
        $email->getHeaders()->add(new MetadataHeader('Color', 'blue'));
        $email->getHeaders()->add(new MetadataHeader('Client-ID', '12345'));
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('message', $payload);
        $this->assertArrayNotHasKey('headers', $payload['message']);
        $this->assertArrayHasKey('tags', $payload['message']);
        $this->assertSame(['password-reset'], $payload['message']['tags']);
        $this->assertArrayHasKey('metadata', $payload['message']);
        $this->assertSame(['Color' => 'blue', 'Client-ID' => '12345'], $payload['message']['metadata']);
    }

    public function testCanHaveMultipleTags()
    {
        $email = new Email();
        $email->getHeaders()->add(new TagHeader('password-reset,user'));
        $email->getHeaders()->add(new TagHeader('another'));
        $envelope = new Envelope(new Address('alice@system.com'), [new Address('bob@system.com')]);

        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('message', $payload);
        $this->assertArrayNotHasKey('headers', $payload['message']);
        $this->assertArrayHasKey('tags', $payload['message']);
        $this->assertSame(['password-reset', 'user', 'another'], $payload['message']['tags']);
    }

    public function testAttachmentWithQuotedPrintableEncoding()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->text('foo')
            ->addPart(new DataPart('SUMMARY:Café', 'invite.ics', 'text/calendar', 'quoted-printable'));

        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke(new MandrillApiTransport('ACCESS_KEY'), $email, Envelope::create($email));

        $this->assertSame('SUMMARY:Café', base64_decode($payload['message']['attachments'][0]['content'], true));
    }

    public function testInlineImageUsesContentIdAsName()
    {
        $imagePart = new DataPart('image-content', 'logo.png', 'image/png');
        $imagePart->asInline();
        $cid = $imagePart->getContentId();

        $email = new Email();
        $email->from('from@example.com')
            ->to('to@example.com')
            ->html(\sprintf('<img src="cid:%s">', $cid))
            ->addPart($imagePart);
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('images', $payload['message']);
        $this->assertCount(1, $payload['message']['images']);
        // The HTML references "cid:<content-id>", so Mandrill's image "name" (which it
        // uses as the Content-ID) must match the part's Content-ID, not the filename.
        $this->assertNotSame('logo.png', $payload['message']['images'][0]['name']);
        $this->assertSame($cid, $payload['message']['images'][0]['name']);
    }

    public function testInlineImageWithoutContentIdKeepsFilenameAsName()
    {
        $imagePart = new DataPart('image-content', 'logo.png', 'image/png');
        $imagePart->asInline();

        $email = new Email();
        $email->from('from@example.com')
            ->to('to@example.com')
            ->html('<img src="cid:logo.png">')
            ->addPart($imagePart);
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('images', $payload['message']);
        $this->assertCount(1, $payload['message']['images']);
        // The HTML references "cid:logo.png" and no Content-ID was set, so the image
        // "name" must keep matching the filename rather than an auto-generated Content-ID.
        $this->assertSame('logo.png', $payload['message']['images'][0]['name']);
    }

    public function testTrackingHeader()
    {
        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $enabled = new Email();
        $enabled->getHeaders()->add(new TrackingHeader(opens: true, clicks: true));
        $enabledPayload = $method->invoke($transport, $enabled, $envelope);
        $this->assertTrue($enabledPayload['message']['track_opens']);
        $this->assertTrue($enabledPayload['message']['track_clicks']);

        $disabled = new Email();
        $disabled->getHeaders()->add(new TrackingHeader(opens: false, clicks: false));
        $disabledPayload = $method->invoke($transport, $disabled, $envelope);
        $this->assertFalse($disabledPayload['message']['track_opens']);
        $this->assertFalse($disabledPayload['message']['track_clicks']);
    }

    public function testTrackingHeaderControlsOpensAndClicksIndependently()
    {
        $transport = new MandrillApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(MandrillApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $email = new Email();
        $email->getHeaders()->add(new TrackingHeader(opens: true));
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertTrue($payload['message']['track_opens']);
        $this->assertArrayNotHasKey('track_clicks', $payload['message']);
    }
}
