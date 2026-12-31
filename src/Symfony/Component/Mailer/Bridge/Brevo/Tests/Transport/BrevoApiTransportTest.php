<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Brevo\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\PhpUnit\ExpectUserDeprecationMessageTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class BrevoApiTransportTest extends TestCase
{
    use ExpectUserDeprecationMessageTrait;

    #[DataProvider('getTransportData')]
    public function testToString(BrevoApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): \Generator
    {
        yield [
            new BrevoApiTransport('ACCESS_KEY'),
            'brevo+api://api.brevo.com',
        ];

        yield [
            (new BrevoApiTransport('ACCESS_KEY'))->setHost('example.com'),
            'brevo+api://example.com',
        ];

        yield [
            (new BrevoApiTransport('ACCESS_KEY'))->setHost('example.com')->setPort(99),
            'brevo+api://example.com:99',
        ];
    }

    public function testCustomHeader()
    {
        $json = json_encode(['"custom_header_1' => 'custom_value_1']);

        $email = new Email();
        $email->getHeaders()
            ->add(new MetadataHeader('custom', $json))
            ->add(new TagHeader('TagInHeaders'))
            ->addTextHeader('foo', 'bar');
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new BrevoApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertArrayHasKey('X-Mailin-Custom', $payload['headers']);
        $this->assertEquals($json, $payload['headers']['X-Mailin-Custom']);

        $this->assertArrayHasKey('tags', $payload);
        $this->assertEquals('TagInHeaders', current($payload['tags']));
        $this->assertArrayHasKey('foo', $payload['headers']);
        $this->assertEquals('bar', $payload['headers']['foo']);
    }

    public function testRemoteTemplate()
    {
        $email = (new RemoteTemplateEmail())
            ->template('42', ['param1' => 'foo', 'param2' => 'bar']);
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new BrevoApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame(42, $payload['templateId']);
        $this->assertSame(['param1' => 'foo', 'param2' => 'bar'], $payload['params']);
        $this->assertArrayNotHasKey('subject', $payload);
        $this->assertArrayNotHasKey('textContent', $payload);
        $this->assertArrayNotHasKey('htmlContent', $payload);
    }

    public function testRemoteTemplateWithNonNumericReference()
    {
        $email = (new RemoteTemplateEmail())
            ->template('welcome');
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new BrevoApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Brevo API expects a numeric template id, "welcome" given.');

        $method->invoke($transport, $email, $envelope);
    }

    #[IgnoreDeprecations]
    #[Group('legacy')]
    public function testDeprecatedTemplateHeaders()
    {
        $this->expectUserDeprecationMessage(\sprintf('Since symfony/brevo-mailer 8.2: Using the "templateid" email header to select a Brevo template is deprecated, use a "%s" instead.', RemoteTemplateEmail::class));
        $this->expectUserDeprecationMessage(\sprintf('Since symfony/brevo-mailer 8.2: Using the "params" email header to define the variables of a Brevo template is deprecated, use a "%s" instead.', RemoteTemplateEmail::class));

        $email = new Email();
        $email->getHeaders()
            ->addTextHeader('templateId', 1)
            ->addParameterizedHeader('params', 'params', ['param1' => 'foo', 'param2' => 'bar']);
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new BrevoApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame(1, $payload['templateId']);
        $this->assertSame(['param1' => 'foo', 'param2' => 'bar'], $payload['params']);
    }

    public function testSendThrowsForErrorResponse()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.brevo.com:8984/v3/smtp/email', $url);
            $this->assertStringContainsString('Accept: */*', $options['headers'][2] ?? $options['request_headers'][1]);

            return new JsonMockResponse(['message' => 'i\'m a teapot'], [
                'http_code' => 418,
            ]);
        });

        $transport = new BrevoApiTransport('ACCESS_KEY', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: i\'m a teapot (code 418).');
        $transport->send($mail);
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.brevo.com:8984/v3/smtp/email', $url);
            $this->assertStringContainsString('Accept: */*', $options['headers'][2] ?? $options['request_headers'][1]);

            return new JsonMockResponse(['messageId' => 'foobar'], [
                'http_code' => 201,
            ]);
        });

        $transport = new BrevoApiTransport('ACCESS_KEY', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('saif.gmati@symfony.com', 'Saif Eddin'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello here!')
            ->html('Hello there!')
            ->addCc('foo@bar.fr')
            ->addBcc('foo@bar.fr')
            ->addReplyTo('foo@bar.fr')
            ->addPart(new DataPart('body'));

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    /**
     * IDN (internationalized domain names) like kältetechnik-xyz.de need to be transformed to ACE
     * (ASCII Compatible Encoding) e.g.xn--kltetechnik-xyz-0kb.de, otherwise brevo api answers with 400 http code.
     *
     * @throws TransportExceptionInterface
     */
    public function testSendForIdnDomains()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.brevo.com:8984/v3/smtp/email', $url);
            $this->assertStringContainsString('Accept: */*', $options['headers'][2] ?? $options['request_headers'][1]);

            $body = json_decode($options['body'], true);
            // to
            $this->assertSame('kältetechnik@xn--kltetechnik-xyz-0kb.de', $body['to'][0]['email']);
            $this->assertSame('Kältetechnik Xyz', $body['to'][0]['name']);
            // sender
            $this->assertSame('info@xn--kltetechnik-xyz-0kb.de', $body['sender']['email']);
            $this->assertSame('Kältetechnik Xyz', $body['sender']['name']);

            return new JsonMockResponse(['messageId' => 'foobar'], [
                'http_code' => 201,
            ]);
        });

        $transport = new BrevoApiTransport('ACCESS_KEY', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('kältetechnik@kältetechnik-xyz.de', 'Kältetechnik Xyz'))
            ->from(new Address('info@kältetechnik-xyz.de', 'Kältetechnik Xyz'))
            ->text('Hello here!')
            ->html('Hello there!');

        $message = $transport->send($mail);

        $this->assertSame('foobar', $message->getMessageId());
    }

    public function testTrackingHeader()
    {
        $transport = new BrevoApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com'), new Address('cc@example.com'), new Address('bcc@example.com')]);

        $enabled = new Email();
        $enabled->cc('cc@example.com');
        $enabled->bcc('bcc@example.com');
        $enabled->getHeaders()->add(new TrackingHeader(opens: true, clicks: true));
        $enabledPayload = $method->invoke($transport, $enabled, $envelope);
        $this->assertTrue($enabledPayload['to'][0]['contactPixelTrackingConsent']);
        $this->assertTrue($enabledPayload['cc'][0]['contactPixelTrackingConsent']);
        $this->assertTrue($enabledPayload['bcc'][0]['contactPixelTrackingConsent']);
        $this->assertArrayNotHasKey('contactPixelTrackingConsent', $enabledPayload['sender']);

        $anonymised = new Email();
        $anonymised->cc('cc@example.com');
        $anonymised->bcc('bcc@example.com');
        $anonymised->getHeaders()->add(new TrackingHeader(opens: false, clicks: false));
        $anonymisedPayload = $method->invoke($transport, $anonymised, $envelope);
        $this->assertFalse($anonymisedPayload['to'][0]['contactPixelTrackingConsent']);
        $this->assertFalse($anonymisedPayload['cc'][0]['contactPixelTrackingConsent']);
        $this->assertFalse($anonymisedPayload['bcc'][0]['contactPixelTrackingConsent']);
        $this->assertArrayNotHasKey('contactPixelTrackingConsent', $anonymisedPayload['sender']);
    }

    public function testTrackingHeaderAnonymisesWhenEitherAspectIsFalse()
    {
        $transport = new BrevoApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $email = new Email();
        $email->getHeaders()->add(new TrackingHeader(opens: true, clicks: false));

        $payload = $method->invoke($transport, $email, $envelope);
        $this->assertFalse($payload['to'][0]['contactPixelTrackingConsent']);
    }

    public function testTrackingHeaderIsNotForwardedAsCustomHeader()
    {
        $transport = new BrevoApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $email = new Email();
        $email->getHeaders()->add(new TrackingHeader(opens: true, clicks: true));

        $payload = $method->invoke($transport, $email, $envelope);
        $this->assertArrayNotHasKey('headers', $payload);
    }

    public function testPlainTextTrackingHeaderIsResolved()
    {
        $transport = new BrevoApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $envelope = new Envelope(new Address('from@example.com'), [new Address('to@example.com')]);

        $email = new Email();
        $email->getHeaders()->addTextHeader('X-Track', 'opens=false; clicks=false');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertFalse($payload['to'][0]['contactPixelTrackingConsent']);
        $this->assertArrayNotHasKey('headers', $payload);
    }

    public function testBodiesEqualToZero()
    {
        $email = (new Email())->from('foo@example.com')->to('bar@example.com')->text('0')->html('0');
        $envelope = new Envelope(new Address('foo@example.com'), [new Address('bar@example.com')]);

        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $payload = $method->invoke(new BrevoApiTransport('ACCESS_KEY'), $email, $envelope);

        $this->assertSame('0', $payload['textContent'] ?? null);
        $this->assertSame('0', $payload['htmlContent'] ?? null);
    }

    public function testNamesEqualToZero()
    {
        $email = (new Email())->from(new Address('foo@example.com', '0'))->to(new Address('bar@example.com', '0'))->text('foo');

        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $payload = $method->invoke(new BrevoApiTransport('ACCESS_KEY'), $email, Envelope::create($email));

        $this->assertSame(['email' => 'foo@example.com', 'name' => '0'], $payload['sender']);
        $this->assertSame([['email' => 'bar@example.com', 'name' => '0']], $payload['to']);
    }

    public function testAttachmentWithQuotedPrintableEncoding()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->text('foo')
            ->addPart(new DataPart('SUMMARY:Café', 'invite.ics', 'text/calendar', 'quoted-printable'));

        $method = new \ReflectionMethod(BrevoApiTransport::class, 'getPayload');
        $payload = $method->invoke(new BrevoApiTransport('ACCESS_KEY'), $email, Envelope::create($email));

        $this->assertSame('SUMMARY:Café', base64_decode($payload['attachment'][0]['content'], true));
    }
}
