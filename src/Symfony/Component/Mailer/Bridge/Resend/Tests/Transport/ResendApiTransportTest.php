<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Resend\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Mailer\Bridge\Resend\Transport\ResendApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\RemoteTemplateEmail;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ResendApiTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(ResendApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): \Generator
    {
        yield [
            new ResendApiTransport('ACCESS_KEY'),
            'resend+api://api.resend.com',
        ];

        yield [
            (new ResendApiTransport('ACCESS_KEY'))->setHost('example.com'),
            'resend+api://example.com',
        ];

        yield [
            (new ResendApiTransport('ACCESS_KEY'))->setHost('example.com')->setPort(99),
            'resend+api://example.com:99',
        ];
    }

    public function testCustomHeader()
    {
        $params = ['param1' => 'foo', 'param2' => 'bar'];

        $email = new Email();
        $email->getHeaders()
            ->add(new MetadataHeader('custom', 'custom_value_1'))
            ->add(new TagHeader('TagInHeaders'))
            ->addTextHeader('x-custom-id', '1')
            ->addParameterizedHeader('x-custom-params', 'custom', $params)
            ->addTextHeader('foo', 'bar');
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new ResendApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(ResendApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame([['name' => 'custom', 'value' => 'custom_value_1']], $payload['tags']);
        $this->assertArrayNotHasKey('X-Metadata-custom', $payload['headers']);
        $this->assertArrayHasKey('X-Tag', $payload['headers']);
        $this->assertEquals('TagInHeaders', $payload['headers']['X-Tag']);
        $this->assertArrayHasKey('x-custom-id', $payload['headers']);
        $this->assertEquals('1', $payload['headers']['x-custom-id']);
        $this->assertArrayHasKey('x-custom-params', $payload['headers']);
        $this->assertEquals('custom; param1=foo; param2=bar', $payload['headers']['x-custom-params']);
        $this->assertArrayHasKey('foo', $payload['headers']);
        $this->assertEquals('bar', $payload['headers']['foo']);
    }

    public function testRemoteTemplate()
    {
        $email = (new RemoteTemplateEmail())
            ->template('tpl_123', ['firstName' => 'Fabien']);
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new ResendApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(ResendApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame(['id' => 'tpl_123', 'variables' => ['firstName' => 'Fabien']], $payload['template']);
        $this->assertArrayNotHasKey('subject', $payload);
        $this->assertArrayNotHasKey('text', $payload);
        $this->assertArrayNotHasKey('html', $payload);
    }

    public function testRemoteTemplateWithSubject()
    {
        $email = (new RemoteTemplateEmail())
            ->subject('Hello!')
            ->template('tpl_123');
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new ResendApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(ResendApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('Hello!', $payload['subject']);
        $this->assertSame(['id' => 'tpl_123'], $payload['template']);
    }

    public function testCustomHeadersAreNotFolded()
    {
        $email = new Email();
        $email->getHeaders()
            ->addTextHeader('X-Name', 'Тони Старк из Мстителей')
            ->addParameterizedHeader('X-Params', 'custom', ['name' => 'Тони Старк из Мстителей']);
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new ResendApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(ResendApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame('=?utf-8?Q?=D0=A2=D0=BE=D0=BD=D0=B8_=D0=A1=D1=82=D0=B0?= =?utf-8?Q?=D1=80=D0=BA_=D0=B8=D0=B7_=D0=9C=D1=81=D1=82=D0=B8=D1=82=D0=B5?= =?utf-8?Q?=D0=BB=D0=B5=D0=B9?=', $payload['headers']['X-Name']);
        $this->assertSame("custom; name*0*=utf-8''%D0%A2%D0%BE%D0%BD%D0%B8%20%D0%A1%D1%82%D0%B0; name*1*=%D1%80%D0%BA%20%D0%B8%D0%B7%20%D0%9C%D1%81; name*2*=%D1%82%D0%B8%D1%82%D0%B5%D0%BB%D0%B5%D0%B9", $payload['headers']['X-Params']);
    }

    public function testSenderAndReturnPathAreNotSentAsCustomHeaders()
    {
        $email = new Email();
        $email->from('fabpot@symfony.com')
            ->sender(new Address('sender@symfony.com', 'Тони Старк из Мстителей'))
            ->returnPath('bounce@symfony.com')
            ->to('tony.stark@marvel.com');

        $transport = new ResendApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(ResendApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, Envelope::create($email));

        $this->assertSame('"Тони Старк из Мстителей" <sender@symfony.com>', $payload['from']);
        $this->assertArrayNotHasKey('headers', $payload);
    }

    public function testSendThrowsForErrorResponse()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.resend.com:8984/emails', $url);
            $this->assertStringContainsString('Accept: */*', $options['headers'][2] ?? $options['request_headers'][1]);

            return new JsonMockResponse(['message' => 'i\'m a teapot'], [
                'http_code' => 418,
            ]);
        });

        $transport = new ResendApiTransport('ACCESS_KEY', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('tony.stark@marvel.com', 'Tony Stark'))
            ->from(new Address('fabpot@symfony.com', 'Fabien'))
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: {"message":"i\'m a teapot"} (code 418).');
        $transport->send($mail);
    }

    public function testSendPreservesZeroBodies()
    {
        $response = new JsonMockResponse(['id' => 'foobar']);
        $transport = new ResendApiTransport('ACCESS_KEY', new MockHttpClient($response));
        $transport->send((new Email())->from('alice@example.com')->to('bob@example.com')->text('0')->html('0'));

        $payload = json_decode($response->getRequestOptions()['body'], true);
        $this->assertSame('0', $payload['text']);
        $this->assertSame('0', $payload['html']);
    }

    public function testSend()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.resend.com:8984/emails', $url);
            $this->assertStringContainsString('Accept: */*', $options['headers'][2] ?? $options['request_headers'][1]);

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });

        $transport = new ResendApiTransport('ACCESS_KEY', $client);
        $transport->setPort(8984);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to(new Address('tony.stark@marvel.com', 'Tony Stark'))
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

    public function testInlineAttachmentWithContentId()
    {
        $payload = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$payload): ResponseInterface {
            $payload = json_decode($options['body'], true);

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new ResendApiTransport('ACCESS_KEY', $client);

        $image = (new DataPart('image', 'logo.png', 'image/png'))->asInline();
        $mail = new Email();
        $mail->subject('Hello!')
            ->to('tony.stark@marvel.com')
            ->from('fabpot@symfony.com')
            ->html('<img src="cid:'.$image->getContentId().'">')
            ->addPart($image)
            ->attach('attachment', 'invoice.txt', 'text/plain');

        $transport->send($mail);

        $this->assertSame([
            ['filename' => 'logo.png', 'content' => base64_encode('image'), 'content_id' => $image->getContentId()],
            ['filename' => 'invoice.txt', 'content' => base64_encode('attachment')],
        ], $payload['attachments']);
    }

    #[DataProvider('provideInlineAttachmentNames')]
    public function testInlineAttachmentWithoutContentId(?string $name, string $expectedContentId)
    {
        $payload = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$payload): ResponseInterface {
            $payload = json_decode($options['body'], true);

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new ResendApiTransport('ACCESS_KEY', $client);

        $mail = new Email();
        $mail->subject('Hello!')
            ->to('tony.stark@marvel.com')
            ->from('fabpot@symfony.com')
            ->html('<img src="cid:'.$name.'">')
            ->embed('content', $name, 'image/png');

        $transport->send($mail);

        $this->assertMatchesRegularExpression($expectedContentId, $payload['attachments'][0]['content_id'] ?? '');
    }

    public static function provideInlineAttachmentNames(): iterable
    {
        yield 'word' => ['logo', '/^logo$/D'];
        yield 'file name' => ['my-logo.min-2.png', '/^my-logo\.min-2\.png$/D'];
        yield 'name with an at sign' => ['logo@2x-dark.min-2.png', '/^logo@2x-dark\.min-2\.png$/D'];
        yield 'longest name' => [str_repeat('a', 127), '/^a{127}$/D'];
        yield 'name that is too long' => [str_repeat('a', 128), '/^[0-9a-f]{32}@symfony$/D'];
        yield 'no name' => [null, '/^[0-9a-f]{32}@symfony$/D'];
        yield 'name with a space' => ['my logo.png', '/^[0-9a-f]{32}@symfony$/D'];
        yield 'name with a trailing line feed' => ["logo.png\n", '/^[0-9a-f]{32}@symfony$/D'];
    }

    public function testSendQuotesTheNamesOfAddresses()
    {
        $payload = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$payload): ResponseInterface {
            $payload = json_decode($options['body'], true);

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });
        $transport = new ResendApiTransport('ACCESS_KEY', $client);
        $mail = new Email();
        $mail->subject('Hello!')
            ->from(new Address('fabpot@symfony.com', 'Potencier, Fabien'))
            ->to(new Address('tony.stark@marvel.com', 'Stark, Tony <tony@stark.example>'))
            ->cc(new Address('pepper.potts@marvel.com', 'Pepper "Pep" Potts'))
            ->bcc(new Address('happy.hogan@marvel.com', 'Avengers: Happy Hogan'))
            ->replyTo(new Address('jarvis@marvel.com', 'J.A.R.V.I.S.'))
            ->text('Hello here!');

        $transport->send($mail);

        $this->assertSame('"Potencier, Fabien" <fabpot@symfony.com>', $payload['from']);
        $this->assertSame(['"Stark, Tony <tony@stark.example>" <tony.stark@marvel.com>'], $payload['to']);
        $this->assertSame(['"Pepper \\"Pep\\" Potts" <pepper.potts@marvel.com>'], $payload['cc']);
        $this->assertSame(['"Avengers: Happy Hogan" <happy.hogan@marvel.com>'], $payload['bcc']);
        $this->assertSame(['"J.A.R.V.I.S." <jarvis@marvel.com>'], $payload['reply_to']);
    }

    public function testReplyToIsNotSentAgainAsACustomHeader()
    {
        $email = new Email();
        $email->replyTo(new Address('tony.stark@marvel.com', 'Тони Старк из Мстителей'), 'pepper.potts@marvel.com');
        $envelope = new Envelope(new Address('alice@system.com', 'Alice'), [new Address('bob@system.com', 'Bob')]);

        $transport = new ResendApiTransport('ACCESS_KEY');
        $method = new \ReflectionMethod(ResendApiTransport::class, 'getPayload');
        $payload = $method->invoke($transport, $email, $envelope);

        $this->assertSame(['"Тони Старк из Мстителей" <tony.stark@marvel.com>', 'pepper.potts@marvel.com'], $payload['reply_to']);
        $this->assertArrayNotHasKey('Reply-To', $payload['headers'] ?? []);
    }

    /**
     * IDN (internationalized domain names) like kältetechnik-xyz.de need to be transformed to ACE
     * (ASCII Compatible Encoding) e.g.xn--kltetechnik-xyz-0kb.de, otherwise resend api answers with 400 http code.
     */
    public function testSendForIdnDomains()
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.resend.com:8984/emails', $url);
            $this->assertStringContainsString('Accept: */*', $options['headers'][2] ?? $options['request_headers'][1]);

            $body = json_decode($options['body'], true);
            // to
            $this->assertSame('"Kältetechnik Xyz" <kältetechnik@xn--kltetechnik-xyz-0kb.de>', $body['to'][0]);
            // sender
            $this->assertStringContainsString('info@xn--kltetechnik-xyz-0kb.de', $body['from']);
            $this->assertStringContainsString('Kältetechnik Xyz', $body['from']);

            return new JsonMockResponse(['id' => 'foobar'], [
                'http_code' => 200,
            ]);
        });

        $transport = new ResendApiTransport('ACCESS_KEY', $client);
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

    public function testAttachmentWithQuotedPrintableEncoding()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->text('foo')
            ->addPart(new DataPart('SUMMARY:Café', 'invite.ics', 'text/calendar', 'quoted-printable'));

        $method = new \ReflectionMethod(ResendApiTransport::class, 'getPayload');
        $payload = $method->invoke(new ResendApiTransport('ACCESS_KEY'), $email, Envelope::create($email));

        $this->assertSame('SUMMARY:Café', base64_decode($payload['attachments'][0]['content'], true));
    }
}
