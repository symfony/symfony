<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Galantis\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Bridge\Galantis\Transport\GalantisApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnconfirmedDeliveryException;
use Symfony\Component\Mailer\Header\MetadataHeader;
use Symfony\Component\Mailer\Header\TagHeader;
use Symfony\Component\Mailer\Header\TrackingHeader;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

class GalantisApiTransportTest extends TestCase
{
    private const ID = '0199a000-0000-7000-8000-000000000201';

    #[DataProvider('getTransportData')]
    public function testToString(GalantisApiTransport $transport, string $expected)
    {
        $this->assertSame($expected, (string) $transport);
    }

    public static function getTransportData(): iterable
    {
        yield [new GalantisApiTransport('KEY'), 'galantis+api://api.engine.galantis.com'];
        yield [(new GalantisApiTransport('KEY'))->setHost('example.com')->setPort(99), 'galantis+api://example.com:99'];
    }

    public function testSend()
    {
        $email = $this->createEmail()
            ->to(new Address('ada@example.com', 'Ada'), 'grace@example.com')
            ->cc('linus@example.com')
            ->bcc('archive@example.com')
            ->replyTo(new Address('help@yourshop.com', 'Help'))
            ->html('<p>Hi Ada</p>')
            ->attach('%PDF-1.4', 'invoice-1001.pdf', 'application/pdf');
        $email->getHeaders()->addTextHeader('X-Order-Number', '1001');
        $email->getHeaders()->addTextHeader('X-Galantis-Idempotency-Key', 'order-1001-packed');
        $email->getHeaders()->add(new TagHeader('order'));
        $email->getHeaders()->add(new TagHeader('packed'));
        $email->getHeaders()->add(new MetadataHeader('order_number', '1001'));

        $sent = (new GalantisApiTransport('KEY', 'transactional', $this->createClient($request)))->send($email);

        $this->assertSame(self::ID, $sent->getMessageId());
        $this->assertSame('POST https://api.engine.galantis.com/api/v1/messages', $request['url']);
        $this->assertContains('Authorization: Bearer KEY', $request['headers']);
        $this->assertContains('Idempotency-Key: order-1001-packed', $request['headers']);
        $this->assertSame([
            'to' => 'ada@example.com',
            'cc' => ['grace@example.com', 'linus@example.com'],
            'bcc' => ['archive@example.com'],
            'from' => '"Your Shop" <orders@news.yourshop.com>',
            'reply_to' => '"Help" <help@yourshop.com>',
            'subject' => 'Your order 1001 is packed',
            'text' => 'Hi Ada',
            'html' => '<p>Hi Ada</p>',
            'attachments' => [['filename' => 'invoice-1001.pdf', 'content' => base64_encode('%PDF-1.4'), 'content_type' => 'application/pdf']],
            'category' => 'transactional',
            'headers' => ['X-Order-Number' => '1001'],
            'tags' => [['name' => 'tag', 'value' => 'order'], ['name' => 'tag-2', 'value' => 'packed'], ['name' => 'order_number', 'value' => '1001']],
        ], $request['json']);
    }

    public function testTheCategoryOfTheEmailWins()
    {
        $email = $this->createEmail();
        $email->getHeaders()->addTextHeader('X-Galantis-Category', 'authentication');

        (new GalantisApiTransport('KEY', 'transactional', $this->createClient($request)))->send($email);

        $this->assertSame('authentication', $request['json']['category']);
        $this->assertArrayNotHasKey('headers', $request['json']);
    }

    public function testEveryEmailHasAnIdempotencyKeyOfItsOwn()
    {
        $transport = new GalantisApiTransport('KEY', null, $this->createClient($request));
        $transport->send($this->createEmail());
        $first = preg_grep('/^Idempotency-Key: [0-9a-f]{32}$/', $request['headers']);
        $transport->send($this->createEmail());

        $this->assertCount(1, $first);
        $this->assertNotSame($first, preg_grep('/^Idempotency-Key: /', $request['headers']));
    }

    #[DataProvider('getEnvelopes')]
    public function testTheEnvelopeDecidesWhoGetsTheEmail(array $recipients, array $expected)
    {
        $email = $this->createEmail()->cc('grace@example.com')->bcc('archive@example.com');
        $envelope = new Envelope(new Address('orders@news.yourshop.com'), \array_map(Address::create(...), $recipients));

        (new GalantisApiTransport('KEY', null, $this->createClient($request)))->send($email, $envelope);

        $this->assertSame($expected, array_intersect_key($request['json'], ['to' => 1, 'cc' => 1, 'bcc' => 1]));
    }

    public static function getEnvelopes(): iterable
    {
        yield 'one address while developing' => [['dev@example.com'], ['to' => 'dev@example.com']];
        yield 'without the blind copy' => [['ada@example.com', 'grace@example.com'], ['to' => 'ada@example.com', 'cc' => ['grace@example.com']]];
        yield 'only the copy' => [['grace@example.com'], ['to' => 'grace@example.com']];
        yield 'an address twice' => [['ada@example.com', 'ADA@example.com'], ['to' => 'ada@example.com']];
        yield 'one more' => [['ada@example.com', 'log@example.com'], ['to' => 'ada@example.com', 'bcc' => ['log@example.com']]];
    }

    public function testAnImageOfTheHtmlHasTheSameIdOnEveryAttempt()
    {
        $bodies = [];
        foreach ([1, 2] as $_) {
            $byId = (new DataPart('second', 'parcel.png', 'image/png'))->asInline();
            $email = $this->createEmail()
                ->html('<img src="cid:@images/logo.png"><img src=\'cid:'.$byId->getContentId().'\'><img src="cid:other.png">')
                ->embed('first', '@images/logo.png', 'image/png')
                ->addPart($byId)
                ->attach('third', 'unknown.bin');
            (new GalantisApiTransport('KEY', null, $this->createClient($request)))->send($email);
            $bodies[] = $request['json'];
        }

        $this->assertSame($bodies[0], $bodies[1]);
        [$logo, $parcel, $file] = $bodies[0]['attachments'];
        $this->assertSame('logo.png', $logo['filename']);
        $this->assertStringStartsWith('file-1-', $logo['content_id']);
        $this->assertSame('<img src="cid:'.$logo['content_id'].'"><img src=\'cid:'.$parcel['content_id'].'\'><img src="cid:other.png">', $bodies[0]['html']);
        $this->assertSame(['filename' => 'unknown.bin', 'content' => base64_encode('third')], $file);
    }

    public function testBodiesAreSentInUtf8()
    {
        $email = $this->createEmail()->text(mb_convert_encoding('Café', 'ISO-8859-1', 'UTF-8'), 'iso-8859-1');

        (new GalantisApiTransport('KEY', null, $this->createClient($request)))->send($email);

        $this->assertSame('Café', $request['json']['text']);
    }

    public function testATrackingHeaderThatAsksForNothingIsNotSent()
    {
        $email = $this->createEmail();
        $email->getHeaders()->add(new TrackingHeader(false, false));

        (new GalantisApiTransport('KEY', null, $this->createClient($request)))->send($email);

        $this->assertArrayNotHasKey('headers', $request['json']);
    }

    #[DataProvider('getUnsupportedEmails')]
    public function testWhatTheApiDoesNotTakeIsRejectedBeforeSending(\Closure $change, string $message)
    {
        $email = $this->createEmail();
        $change($email);
        $client = new MockHttpClient(fn () => $this->fail('Nothing should be sent.'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        (new GalantisApiTransport('KEY', null, $client))->send($email);
    }

    public static function getUnsupportedEmails(): iterable
    {
        yield 'two senders' => [static fn (Email $email) => $email->addFrom('second@news.yourshop.com'), 'The Galantis API takes one "From" address, 2 given.'];
        yield 'two reply addresses' => [static fn (Email $email) => $email->replyTo('a@example.com', 'b@example.com'), 'The Galantis API takes one "Reply-To" address, 2 given.'];
        yield 'twelve people' => [static fn (Email $email) => $email->bcc(...\array_map(static fn ($i) => $i.'@example.com', range(1, 11))), 'does not support more than 11 recipients, 12 given.'];
        yield 'nobody in To' => [static fn (Email $email) => $email->bcc('b@example.com')->getHeaders()->remove('To'), 'needs an address in "To"'];
        yield 'a header of the provider' => [static fn (Email $email) => $email->getHeaders()->addTextHeader('List-Unsubscribe', '<https://example.com>'), 'does not take the "List-Unsubscribe" header'];
        yield 'a header twice' => [static function (Email $email) {
            $email->getHeaders()->addTextHeader('X-A', '1');
            $email->getHeaders()->addTextHeader('X-A', '2');
        }, 'takes a header once, "X-A" is given twice.'];
        yield 'tracking' => [static fn (Email $email) => $email->getHeaders()->add(new TrackingHeader(true)), 'Galantis tracks opens and clicks per sending domain, not per email.'];
        yield 'an unknown charset' => [static fn (Email $email) => $email->text('Hi', 'x-unknown'), 'the "x-unknown" charset cannot be converted to it.'];
    }

    public function testAnEnvelopeThatNamesNobodyOfTheEmailIsRejected()
    {
        $envelope = new Envelope(new Address('orders@news.yourshop.com'), [new Address('a@example.com'), new Address('b@example.com')]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The envelope has 2 recipients and the email names none of them in "To" or "Cc"');

        (new GalantisApiTransport('KEY', null, new MockHttpClient()))->send($this->createEmail(), $envelope);
    }

    public function testARefusedEmailIsNotGivenToTheNextTransport()
    {
        $client = new MockHttpClient(new JsonMockResponse([
            'id' => self::ID,
            'status' => 'refused',
            'refused_recipient' => '/bcc/0',
            'decision' => ['admitted' => false, 'gate' => 'suppression', 'reason' => 'recipient_suppressed', 'fix' => 'Do not write to this person again.'],
        ], ['http_code' => 202]));
        $next = $this->createMock(TransportInterface::class);
        $next->expects($this->never())->method('send');

        try {
            (new FailoverTransport([new GalantisApiTransport('KEY', 'transactional', $client), $next]))->send($this->createEmail());
            $this->fail('The refusal should be thrown.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(TransportExceptionInterface::class, $e);
            $this->assertSame('Galantis refused the email, and nobody got it (reason "recipient_suppressed", at "/bcc/0"). Do not write to this person again.', $e->getMessage());
        }
    }

    public function testAnEmailThatWaitsForApprovalIsNotGivenToTheNextTransport()
    {
        $client = new MockHttpClient(new JsonMockResponse(['id' => self::ID, 'status' => 'waiting_for_approval'], ['http_code' => 202]));
        $next = $this->createMock(TransportInterface::class);
        $next->expects($this->never())->method('send');

        $message = (new FailoverTransport([new GalantisApiTransport('KEY', null, $client), $next]))->send($this->createEmail());

        $this->assertSame(self::ID, $message->getMessageId());
    }

    #[DataProvider('getFinalErrors')]
    public function testAFinalErrorIsNotGivenToTheNextTransport(int $code, string $rule)
    {
        $client = new MockHttpClient($this->createError($code, $rule));
        $next = $this->createMock(TransportInterface::class);
        $next->expects($this->never())->method('send');

        try {
            (new FailoverTransport([new GalantisApiTransport('KEY', null, $client), $next]))->send($this->createEmail());
            $this->fail('The error should be thrown.');
        } catch (RuntimeException $e) {
            $this->assertNotInstanceOf(TransportExceptionInterface::class, $e);
        }
    }

    public static function getFinalErrors(): iterable
    {
        yield 'the address is refused' => [422, 'recipient_not_accepted'];
        yield 'nobody can accept the email now' => [409, 'approval_unavailable'];
        yield 'nobody can be shown the whole email' => [409, 'approval_content_unsettled'];
        yield 'too many emails wait for approval' => [429, 'approval_request_limit'];
    }

    #[DataProvider('getUnconfirmedDeliveries')]
    public function testAnEmailThatMayHaveBeenTakenIsUnconfirmed(string $rule)
    {
        $this->expectException(UnconfirmedDeliveryException::class);

        (new GalantisApiTransport('KEY', null, new MockHttpClient($this->createError(409, $rule))))->send($this->createEmail());
    }

    public static function getUnconfirmedDeliveries(): iterable
    {
        yield 'the first request is still running' => ['idempotency_in_flight'];
        yield 'the key was used for another email' => ['idempotency_key_reused'];
    }

    public function testAnErrorNamesItsRuleAndWhatToDo()
    {
        $transport = new GalantisApiTransport('KEY', null, new MockHttpClient($this->createError(422, 'sending_domain_unverified')));

        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('Unable to send an email: The given data was invalid (reason "sending_domain_unverified", at "/from", code 422). Verify the domain.');

        $transport->send($this->createEmail());
    }

    #[DataProvider('getUnreadableAnswers')]
    public function testUnreadableAnswer(MockResponse $response, string $message)
    {
        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage($message);

        (new GalantisApiTransport('KEY', null, new MockHttpClient($response)))->send($this->createEmail());
    }

    public static function getUnreadableAnswers(): iterable
    {
        yield 'no JSON' => [new MockResponse('<html>', ['http_code' => 502]), 'Unable to send an email: the answer cannot be read (code 502).'];
        yield 'no answer' => [new MockResponse('', ['error' => 'Connection reset']), 'Could not reach the remote Galantis server.'];
        yield 'no status' => [new JsonMockResponse(['id' => self::ID], ['http_code' => 202]), 'the answer has no status.'];
    }

    private function createEmail(): Email
    {
        return (new Email())
            ->from(new Address('orders@news.yourshop.com', 'Your Shop'))
            ->to('ada@example.com')
            ->subject('Your order 1001 is packed')
            ->text('Hi Ada');
    }

    private function createError(int $code, string $rule): MockResponse
    {
        return new JsonMockResponse(['error' => [
            'code' => 'validation_failed',
            'message' => 'The given data was invalid.',
            'fix' => 'Verify the domain.',
            'details' => [['pointer' => '/from', 'rule' => $rule, 'message' => 'The field is not valid.']],
        ]], ['http_code' => $code]);
    }

    private function createClient(?array &$request): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options) use (&$request) {
            $request = ['url' => $method.' '.$url, 'headers' => $options['headers'], 'json' => json_decode($options['body'], true, flags: \JSON_THROW_ON_ERROR)];

            return new JsonMockResponse(['id' => self::ID, 'status' => 'queued', 'decision' => ['admitted' => true]], ['http_code' => 202]);
        });
    }
}
