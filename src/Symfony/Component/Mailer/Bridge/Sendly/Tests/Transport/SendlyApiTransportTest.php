<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sendly\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Sendly\Transport\SendlyApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\ResponseInterface;

class SendlyApiTransportTest extends TestCase
{
    #[DataProvider('getTransportData')]
    public function testToString(SendlyApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): array
    {
        return [
            [
                new SendlyApiTransport('KEY'),
                'sendly+api://api.sendly.now',
            ],
            [
                (new SendlyApiTransport('KEY'))->setHost('example.com'),
                'sendly+api://example.com',
            ],
            [
                (new SendlyApiTransport('KEY'))->setHost('example.com')->setPort(99),
                'sendly+api://example.com:99',
            ],
        ];
    }

    public function testSend()
    {
        $email = (new Email())
            ->from(new Address('foo@example.com', 'Ms. Foo Bar'))
            ->to(new Address('bar@example.com', 'Mr. Recipient'))
            ->cc('cc@example.com')
            ->bcc('baz@example.com')
            ->replyTo('reply@example.com')
            ->subject('Hello!')
            ->html('<p>Hello There!</p>');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.sendly.now/api/emails', $url);
            $this->assertContains('Authorization: Bearer KEY', $options['headers']);
            $this->assertSame([
                'to' => [['email' => 'bar@example.com', 'name' => 'Mr. Recipient']],
                'from' => ['email' => 'foo@example.com', 'name' => 'Ms. Foo Bar'],
                'body' => '<p>Hello There!</p>',
                'subject' => 'Hello!',
                'reply' => 'reply@example.com',
                'cc' => ['cc@example.com'],
                'bcc' => ['baz@example.com'],
            ], json_decode($options['body'], true));

            return $this->accepted(['6f1c1b3e-9a7b-4f0b-8f43-0d2f5b0a7c11']);
        });

        $sentMessage = (new SendlyApiTransport('KEY', $client))->send($email);

        $this->assertSame('6f1c1b3e-9a7b-4f0b-8f43-0d2f5b0a7c11', $sentMessage->getMessageId());
    }

    public function testAddressesWithoutNameAreSentAsPlainStrings()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $payload = json_decode($options['body'], true);

            $this->assertSame('foo@example.com', $payload['from']);
            $this->assertSame(['bar@example.com'], $payload['to']);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testBodyPrefersHtmlOverText()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!')
            ->html('<p>Hello There!</p>');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('<p>Hello There!</p>', json_decode($options['body'], true)['body']);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testBodyFallsBackToText()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('Hello There!', json_decode($options['body'], true)['body']);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testSendsOneRequestForAllToRecipients()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('one@example.com', new Address('two@example.com', 'Two'))
            ->subject('Hello!')
            ->text('Hello There!');

        $payloads = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$payloads): ResponseInterface {
            $payloads[] = json_decode($options['body'], true);

            return $this->accepted(['id-1', 'id-2']);
        });

        (new SendlyApiTransport('KEY', $client))->send($email);

        $this->assertCount(1, $payloads);
        $this->assertSame(['one@example.com', ['email' => 'two@example.com', 'name' => 'Two']], $payloads[0]['to']);
    }

    public function testCopiesAreSentInTheSameRequest()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('one@example.com', 'two@example.com')
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $payloads = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$payloads): ResponseInterface {
            $payloads[] = json_decode($options['body'], true);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);

        $this->assertCount(1, $payloads);
        $this->assertSame(['one@example.com', 'two@example.com'], $payloads[0]['to']);
        $this->assertSame(['cc@example.com'], $payloads[0]['cc']);
        $this->assertSame(['bcc@example.com'], $payloads[0]['bcc']);
    }

    public function testCopiesAreKeptWhenTheSameAddressObjectIsInToAndBcc()
    {
        $boss = new Address('boss@example.com');
        $email = (new Email())
            ->from('foo@example.com')
            ->to($boss, 'team@example.com')
            ->bcc($boss, 'audit@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $payloads = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$payloads): ResponseInterface {
            $payloads[] = json_decode($options['body'], true);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);

        $this->assertCount(1, $payloads);
        $this->assertSame(['team@example.com'], $payloads[0]['to']);
        $this->assertSame(['boss@example.com', 'audit@example.com'], $payloads[0]['bcc']);
    }

    public function testMessageIdIsTheOneOfTheFirstMessage()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('one@example.com', 'two@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $client = new MockHttpClient(fn (): ResponseInterface => $this->accepted(['id-1', 'id-2']));

        $sentMessage = (new SendlyApiTransport('KEY', $client))->send($email);

        $this->assertSame('id-1', $sentMessage->getMessageId());
    }

    public function testRecipientsComeFromTheEnvelope()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('customer1@example.com', 'customer2@example.com')
            ->subject('Hello!')
            ->text('Hello There!');
        $envelope = new Envelope(new Address('foo@example.com'), [new Address('dev@example.com')]);

        $recipients = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$recipients): ResponseInterface {
            $recipients = json_decode($options['body'], true)['to'];

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email, $envelope);

        $this->assertSame(['dev@example.com'], $recipients);
    }

    public function testCopiesTheEnvelopeDoesNotCarryAreDropped()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('customer@example.com')
            ->cc('cc@example.com')
            ->bcc('bcc@example.com')
            ->subject('Hello!')
            ->text('Hello There!');
        $envelope = new Envelope(new Address('foo@example.com'), [new Address('dev@example.com')]);

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $payload = json_decode($options['body'], true);

            $this->assertArrayNotHasKey('cc', $payload);
            $this->assertArrayNotHasKey('bcc', $payload);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email, $envelope);
    }

    public function testBccOnlyEmailIsSentToEachRecipient()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->bcc('x@example.com', 'y@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $payloads = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$payloads): ResponseInterface {
            $payloads[] = json_decode($options['body'], true);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);

        $this->assertCount(1, $payloads);
        $this->assertSame(['x@example.com', 'y@example.com'], $payloads[0]['to']);
        $this->assertArrayNotHasKey('bcc', $payloads[0]);
    }

    public function testCcOnlyEmailIsSentToEachRecipient()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->cc('cc1@example.com', 'cc2@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $payloads = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$payloads): ResponseInterface {
            $payloads[] = json_decode($options['body'], true);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);

        $this->assertCount(1, $payloads);
        $this->assertSame(['cc1@example.com', 'cc2@example.com'], $payloads[0]['to']);
        $this->assertArrayNotHasKey('cc', $payloads[0]);
    }

    public function testEnvelopeWithOnlyCopiesIsSentToThemOnly()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('customer@example.com')
            ->cc('cc1@example.com', 'cc2@example.com')
            ->bcc('bcc@example.com')
            ->subject('Hello!')
            ->text('Hello There!');
        $envelope = new Envelope(new Address('foo@example.com'), [new Address('cc1@example.com')]);

        $payloads = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$payloads): ResponseInterface {
            $payloads[] = json_decode($options['body'], true);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email, $envelope);

        $this->assertCount(1, $payloads);
        $this->assertSame(['cc1@example.com'], $payloads[0]['to']);
        $this->assertArrayNotHasKey('cc', $payloads[0]);
        $this->assertArrayNotHasKey('bcc', $payloads[0]);
    }

    public function testFromHeaderWinsOverTheEnvelopeSender()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');
        $envelope = new Envelope(new Address('sender@example.com'), [new Address('bar@example.com')]);

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('foo@example.com', json_decode($options['body'], true)['from']);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email, $envelope);
    }

    public function testEnvelopeSenderIsUsedWhenThereIsNoFromHeader()
    {
        $email = (new Email())
            ->sender('sender@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame('sender@example.com', json_decode($options['body'], true)['from']);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testMultipleReplyToAddressesAreRefused()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->replyTo('a@example.com', 'b@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $client = new MockHttpClient(fn (): ResponseInterface => $this->accepted());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Sendly accepts a single Reply-To address.');

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testCustomHeadersAreForwarded()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');
        $email->getHeaders()->addTextHeader('X-Campaign', 'welcome');
        $email->getHeaders()->addTextHeader('In-Reply-To', '<prev@example.com>');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame(
                ['X-Campaign' => 'welcome', 'In-Reply-To' => '<prev@example.com>'],
                json_decode($options['body'], true)['headers'],
            );

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    #[DataProvider('getReservedHeaders')]
    public function testReservedHeadersAreNotForwarded(string $name)
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');
        $email->getHeaders()->addTextHeader($name, 'value');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertArrayNotHasKey('headers', json_decode($options['body'], true));

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public static function getReservedHeaders(): iterable
    {
        yield ['MIME-Version'];
        yield ['Content-Type'];
        yield ['Content-Transfer-Encoding'];
        yield ['Content-Disposition'];
        yield ['DKIM-Signature'];
        yield ['DomainKey-Signature'];
        yield ['Received'];
        yield ['Authentication-Results'];
        yield ['List-Unsubscribe'];
        yield ['list-unsubscribe-post'];
        yield ['X-Sendly-Foo'];
        yield ['X-SES-CONFIGURATION-SET'];
        yield ['Resent-From'];
        yield ['ARC-Seal'];
    }

    public function testSenderReturnPathMessageIdAndDateAreNotForwarded()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->sender('sender@example.com')
            ->returnPath('bounce@example.com')
            ->date(new \DateTimeImmutable('2026-01-01 10:00:00'))
            ->subject('Hello!')
            ->text('Hello There!');
        $email->getHeaders()->addIdHeader('Message-ID', 'id@example.com');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertArrayNotHasKey('headers', json_decode($options['body'], true));

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testTagHeadersBecomeTags()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');
        $email->getHeaders()->add(new TagHeader('welcome'));
        $email->getHeaders()->add(new TagHeader('onboarding'));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $payload = json_decode($options['body'], true);

            $this->assertSame(['welcome', 'onboarding'], $payload['tags']);
            $this->assertArrayNotHasKey('headers', $payload);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testMetadataHeadersAreNotForwarded()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');
        $email->getHeaders()->add(new MetadataHeader('order', '42'));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertArrayNotHasKey('headers', json_decode($options['body'], true));

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testSendWithAttachment()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!')
            ->addPart(new DataPart('body', 'attachment.txt', 'text/plain'));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame([[
                'filename' => 'attachment.txt',
                'content' => base64_encode('body'),
                'contentType' => 'text/plain',
                'disposition' => 'attachment',
            ]], json_decode($options['body'], true)['attachments']);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testSendWithInlineAttachment()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->html('<img src="cid:logo@example.com">')
            ->addPart((new DataPart('body', 'logo.png', 'image/png'))->asInline()->setContentId('logo@example.com'));

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $this->assertSame([[
                'filename' => 'logo.png',
                'content' => base64_encode('body'),
                'contentType' => 'image/png',
                'disposition' => 'inline',
                'contentId' => 'logo@example.com',
            ]], json_decode($options['body'], true)['attachments']);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testEmbeddedImageUsesItsNameAsContentId()
    {
        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->html('<img src="cid:logo.png">')
            ->embed('body', 'logo.png', 'image/png');

        $client = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            $attachment = json_decode($options['body'], true)['attachments'][0];

            $this->assertSame('inline', $attachment['disposition']);
            $this->assertSame('logo.png', $attachment['contentId']);

            return $this->accepted();
        });

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testSendThrowsForValidationErrors()
    {
        $client = new MockHttpClient(static fn (): ResponseInterface => new JsonMockResponse([
            'success' => false,
            'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'tags.0: Invalid tag'],
        ], ['http_code' => 400]));

        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: tags.0: Invalid tag (code 400).');

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testSendThrowsForErrorEnvelope()
    {
        $client = new MockHttpClient(static fn (): ResponseInterface => new JsonMockResponse(['success' => false, 'error' => ['code' => 'UNAUTHORIZED', 'message' => 'Invalid API key']], ['http_code' => 401]));

        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: Invalid API key (code 401).');

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testSendThrowsForANonJsonResponse()
    {
        $client = new MockHttpClient(static fn (): ResponseInterface => new MockResponse('Bad Gateway', ['http_code' => 502]));

        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: Bad Gateway (code 502).');

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testSendThrowsForAJsonResponseWithoutAMessage()
    {
        $client = new MockHttpClient(static fn (): ResponseInterface => new JsonMockResponse(['foo' => 'bar'], ['http_code' => 500]));

        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: {"foo":"bar"} (code 500).');

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    public function testSendThrowsWhenTheServerCannotBeReached()
    {
        $client = new MockHttpClient(static fn (): ResponseInterface => new MockResponse('', ['error' => 'Connection refused']));

        $email = (new Email())
            ->from('foo@example.com')
            ->to('bar@example.com')
            ->subject('Hello!')
            ->text('Hello There!');

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Could not reach the remote Sendly server.');

        (new SendlyApiTransport('KEY', $client))->send($email);
    }

    private function accepted(array $ids = ['b6a2d9f0-1d54-4f0e-9d3b-0c4d6f1a2e55']): ResponseInterface
    {
        $emails = array_map(static fn (string $id): array => ['contact' => ['id' => 'c-'.$id, 'email' => 'bar@example.com'], 'email' => $id], $ids);

        return new JsonMockResponse(['success' => true, 'data' => ['emails' => $emails, 'timestamp' => '2026-12-05T10:00:00.000Z']]);
    }
}
