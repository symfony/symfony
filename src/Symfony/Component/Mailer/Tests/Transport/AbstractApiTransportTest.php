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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\ResponseInterface;

class AbstractApiTransportTest extends TestCase
{
    /**
     * @dataProvider provideGetRecipients
     */
    public function testGetRecipientsExcludesCcAndBcc(array $expected, ?array $envelopeRecipients)
    {
        $email = (new Email())
            ->to(new Address('alice@example.com', 'Alice'), 'bob@example.com')
            ->cc('carol@example.com')
            ->bcc('dave@example.com', 'bob@example.com');

        $envelope = null === $envelopeRecipients ? Envelope::create($email) : new Envelope(new Address('bounces@example.com'), array_map(static function (string $address) {
            return new Address($address);
        }, $envelopeRecipients));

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

        $this->assertSame($expected, array_map(static function (Address $address) {
            return $address->toString();
        }, $transport->getRecipients($email, $envelope)));
    }

    public static function provideGetRecipients(): iterable
    {
        yield 'envelope created from the email' => [['"Alice" <alice@example.com>', 'bob@example.com'], null];
        yield 'envelope with the recipients of the email' => [['bob@example.com', 'alice@example.com'], ['dave@example.com', 'carol@example.com', 'bob@example.com', 'alice@example.com']];
        yield 'envelope with other recipients' => [['staging@example.com'], ['staging@example.com', 'dave@example.com']];
    }

    /**
     * @dataProvider provideEnvelopeRecipients
     */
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
        yield 'only other recipients' => [['staging@example.com', 'qa@example.com'], ['dave@example.com'], ['staging@example.com', 'qa@example.com']];
    }
}
