<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\LogicException;
use Symfony\Component\Mailer\Exception\RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\HttpClient\ResponseInterface;

class AbstractApiTransportTest extends TestCase
{
    public function testFailoverWhenRequestThrowsBeforeReturningAResponse()
    {
        $client = new MockHttpClient(static function () {
            throw new \Symfony\Component\HttpClient\Exception\TransportException('Connection failed');
        });
        $api = new class($client) extends AbstractApiTransport {
            protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
            {
                return $this->client->request('POST', 'https://example.org/');
            }

            public function __toString(): string
            {
                return 'api';
            }
        };
        $transport = new \Symfony\Component\Mailer\Transport\FailoverTransport([$api, new \Symfony\Component\Mailer\Transport\NullTransport()]);

        $this->assertNotNull($transport->send((new Email())->from('a@example.org')->to('b@example.org')->text('Alert')));
    }

    public function testSendThrowsWhenTheOriginalMessageIsNotAMimeMessage()
    {
        $transport = new class(new MockHttpClient()) extends AbstractApiTransport {
            protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
            {
                throw new \BadMethodCallException('This method should never be called.');
            }

            public function __toString(): string
            {
                return 'api://test';
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(\sprintf('Unable to send message with the "%s" transport: the message must be an instance of "%s" (got "%s"). An API transport builds its payload from the message fields; use an SMTP transport to send a raw message.', $transport::class, Message::class, RawMessage::class));

        $transport->send(new RawMessage('Raw email content'), new Envelope(new Address('fabien@symfony.com'), [new Address('helene@symfony.com')]));
    }

    #[DataProvider('provideCcAndBccSentToApi')]
    public function testCcAndBccNotInTheEnvelopeAreNotSent(array $expectedTo, array $expectedCc, array $expectedBcc, array $envelopeRecipients)
    {
        $email = (new Email())
            ->from('app@example.com')
            ->to('alice@example.com')
            ->cc('Carol@example.com', 'erin@example.com')
            ->bcc('dave@example.com')
            ->text('content');

        $envelope = new Envelope(new Address('bounces@example.com'), \array_map(static fn (string $address) => new Address($address), $envelopeRecipients));

        $transport = new class(new MockHttpClient()) extends AbstractApiTransport {
            public ?Email $sent = null;
            public array $to = [];

            protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
            {
                $this->sent = $email;
                $this->to = $this->getRecipients($email, $envelope);

                return new MockResponse();
            }

            public function __toString(): string
            {
                return 'api://test';
            }
        };

        $sentMessage = $transport->send($email, $envelope);

        $this->assertNotNull($transport->sent);
        $this->assertSame($expectedTo, \array_map(static fn (Address $address) => $address->getAddress(), $transport->to));
        $this->assertSame($expectedCc, \array_map(static fn (Address $address) => $address->getAddress(), $transport->sent->getCc()));
        $this->assertSame($expectedBcc, \array_map(static fn (Address $address) => $address->getAddress(), $transport->sent->getBcc()));
        // the original message, read later by listeners and the profiler, is left untouched
        $this->assertCount(2, $sentMessage->getOriginalMessage()->getCc());
        $this->assertCount(1, $sentMessage->getOriginalMessage()->getBcc());
    }

    public static function provideCcAndBccSentToApi(): iterable
    {
        yield 'envelope redirected to another recipient' => [['dev@example.com'], [], [], ['dev@example.com']];
        yield 'envelope with all the recipients' => [['alice@example.com'], ['Carol@example.com', 'erin@example.com'], ['dave@example.com'], ['alice@example.com', 'Carol@example.com', 'erin@example.com', 'dave@example.com']];
        yield 'envelope with some of the recipients' => [['alice@example.com'], ['erin@example.com'], [], ['alice@example.com', 'erin@example.com']];
        yield 'envelope recipient in another case' => [['alice@example.com'], ['erin@example.com'], ['dave@example.com', 'carol@example.com'], ['alice@example.com', 'carol@example.com', 'erin@example.com', 'dave@example.com']];
    }

    #[DataProvider('provideBodies')]
    public function testBodiesFromResourcesAreReadBeforeTheyAreSentToApi(bool $isTextResource, bool $isHtmlResource)
    {
        $createBody = static function (string $content, bool $isResource) {
            if (!$isResource) {
                return $content;
            }

            $resource = fopen('php://memory', 'r+');
            fwrite($resource, $content);

            return $resource;
        };

        $email = (new Email())
            ->from('app@example.com')
            ->to('alice@example.com')
            ->text($text = $createBody('text content', $isTextResource), 'iso-8859-1')
            ->html($html = $createBody('<p>html content</p>', $isHtmlResource), 'iso-8859-2');

        $transport = new class(new MockHttpClient()) extends AbstractApiTransport {
            public ?Email $sent = null;

            protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
            {
                $this->sent = $email;

                return new MockResponse();
            }

            public function __toString(): string
            {
                return 'api://test';
            }
        };

        $transport->send($email);
        $this->assertSame('text content', $transport->sent->getTextBody());
        $this->assertSame('<p>html content</p>', $transport->sent->getHtmlBody());

        $email->toString();
        $sentMessage = $transport->send($email);
        $this->assertSame('text content', $transport->sent->getTextBody());
        $this->assertSame('iso-8859-1', $transport->sent->getTextCharset());
        $this->assertSame('<p>html content</p>', $transport->sent->getHtmlBody());
        $this->assertSame('iso-8859-2', $transport->sent->getHtmlCharset());

        $this->assertSame($text, $sentMessage->getOriginalMessage()->getTextBody());
        $this->assertSame($html, $sentMessage->getOriginalMessage()->getHtmlBody());
    }

    public function testBodyFromNonSeekableResourceIsNotSentEmpty()
    {
        $email = (new Email())
            ->from('app@example.com')
            ->to('alice@example.com')
            ->text(popen('echo content', 'r'));

        $transport = new class(new MockHttpClient()) extends AbstractApiTransport {
            public ?Email $sent = null;

            protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
            {
                $this->sent = $email;

                return new MockResponse();
            }

            public function __toString(): string
            {
                return 'api://test';
            }
        };

        $transport->send($email);
        $this->assertSame('content', trim($transport->sent->getTextBody()));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The body of the email comes from a resource that cannot be read again.');

        $transport->send($email);
    }

    public static function provideBodies(): iterable
    {
        yield 'text and html resources' => [true, true];
        yield 'text resource' => [true, false];
        yield 'html resource' => [false, true];
        yield 'strings' => [false, false];
    }

    #[DataProvider('provideGetRecipients')]
    public function testGetRecipientsExcludesCcAndBcc(array $expected, ?array $envelopeRecipients)
    {
        $email = (new Email())
            ->to(new Address('alice@example.com', 'Alice'), 'bob@example.com')
            ->cc('carol@example.com')
            ->bcc('dave@example.com', 'bob@example.com');

        $envelope = null === $envelopeRecipients ? Envelope::create($email) : new Envelope(new Address('bounces@example.com'), \array_map(static fn (string $address) => new Address($address), $envelopeRecipients));

        $transport = new class(new MockHttpClient()) extends AbstractApiTransport {
            public function getRecipients(Email $email, Envelope $envelope): array
            {
                return parent::getRecipients($email, $envelope);
            }

            protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
            {
                throw new \BadMethodCallException('This method should never be called.');
            }

            public function __toString(): string
            {
                return 'api://test';
            }
        };

        $this->assertSame($expected, \array_map(static fn (Address $address) => $address->toString(), $transport->getRecipients($email, $envelope)));
    }

    public static function provideGetRecipients(): iterable
    {
        yield 'envelope created from the email' => [['"Alice" <alice@example.com>', 'bob@example.com'], null];
        yield 'envelope with the recipients of the email' => [['bob@example.com', 'alice@example.com'], ['dave@example.com', 'carol@example.com', 'bob@example.com', 'alice@example.com']];
        yield 'envelope with other recipients' => [['staging@example.com'], ['staging@example.com', 'dave@example.com']];
    }

    #[DataProvider('provideSenders')]
    public function testFromIsPreferredOverReturnPathAsSender(string $expected, string $expectedInSentMessage, Email $email, ?Envelope $envelope = null)
    {
        $transport = new class(new MockHttpClient()) extends AbstractApiTransport {
            public ?Envelope $envelope = null;

            protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
            {
                $this->envelope = $envelope;

                return new MockResponse();
            }

            public function __toString(): string
            {
                return 'api://test';
            }
        };

        $sentMessage = $transport->send($email->to(new Address('alice@example.com', 'Alice'))->text('content'), $envelope);

        $this->assertSame($expected, $transport->envelope->getSender()->toString());
        $this->assertSame($expectedInSentMessage, $sentMessage->getEnvelope()->getSender()->toString());
        $this->assertEquals($sentMessage->getEnvelope()->getRecipients(), $transport->envelope->getRecipients());
    }

    public static function provideSenders(): iterable
    {
        $from = new Address('app@example.com', 'App');
        $bounces = new Address('bounces@example.com');

        yield 'From' => ['"App" <app@example.com>', '"App" <app@example.com>', (new Email())->from($from)];
        yield 'From and Return-Path' => ['"App" <app@example.com>', 'bounces@example.com', (new Email())->from($from, 'other@example.com')->returnPath($bounces)];
        yield 'From with a non-ASCII local part and Return-Path' => ['bounces@example.com', 'bounces@example.com', (new Email())->from('dømi@example.com')->returnPath($bounces)];
        yield 'Sender' => ['sender@example.com', 'sender@example.com', (new Email())->sender('sender@example.com')->returnPath($bounces)];
        yield 'Sender with the address of Return-Path' => ['bounces@example.com', 'bounces@example.com', (new Email())->from($from)->sender($bounces)->returnPath($bounces)];
        yield 'explicit envelope' => ['bounces@example.com', 'bounces@example.com', (new Email())->from($from)->returnPath($bounces), new Envelope($bounces, [new Address('alice@example.com')])];

        $email = (new Email())->from($from)->returnPath($bounces);
        $envelope = Envelope::create($email);
        $envelope->setSender(new Address('bounces@example.com'));
        yield 'sender set on the envelope created from the email' => ['bounces@example.com', 'bounces@example.com', $email, $envelope];
    }

    #[DataProvider('provideEnvelopeRecipients')]
    public function testRecipientsThatAreOnlyInTheEnvelopeAreHiddenFromTheOthers(array $expectedTo, array $expectedBcc, array $envelopeRecipients)
    {
        $transport = new class(new MockHttpClient(new MockResponse())) extends AbstractApiTransport {
            public $to = [];
            public $bcc = [];

            protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
            {
                $this->to = $this->stringifyAddresses($this->getRecipients($email, $envelope));
                $this->bcc = $this->stringifyAddresses($email->getBcc());

                return $this->client->request('POST', 'https://example.com');
            }

            public function __toString(): string
            {
                return 'api://test';
            }
        };

        $email = (new Email())
            ->from('newsletter@example.com')
            ->to('alice@example.com', 'bob@example.com')
            ->cc('carol@example.com')
            ->bcc('dave@example.com')
            ->text('Hello');

        $transport->send($email, new Envelope(new Address('bounces@example.com'), Address::createArray($envelopeRecipients)));

        $this->assertSame($expectedTo, $transport->to);
        $this->assertSame($expectedBcc, $transport->bcc);
        $this->assertCount(1, $email->getBcc());
    }

    public static function provideEnvelopeRecipients(): iterable
    {
        yield 'same recipients as the email' => [['alice@example.com', 'bob@example.com'], ['dave@example.com'], ['alice@example.com', 'bob@example.com', 'carol@example.com', 'dave@example.com']];
        yield 'one more recipient' => [['alice@example.com', 'bob@example.com'], ['dave@example.com', 'archive@example.com'], ['alice@example.com', 'archive@example.com', 'bob@example.com', 'carol@example.com', 'dave@example.com']];
        yield 'only other recipients' => [['staging@example.com', 'qa@example.com'], [], ['staging@example.com', 'qa@example.com']];
    }
}
