<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Smsbox\Tests;

use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Smsbox\Enum\Day;
use Symfony\Component\Notifier\Bridge\Smsbox\Enum\Encoding;
use Symfony\Component\Notifier\Bridge\Smsbox\Enum\Mode;
use Symfony\Component\Notifier\Bridge\Smsbox\Enum\Strategy;
use Symfony\Component\Notifier\Bridge\Smsbox\SmsboxOptions;
use Symfony\Component\Notifier\Bridge\Smsbox\SmsboxTransport;
use Symfony\Component\Notifier\Exception\TransportException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Test\TransportTestCase;
use Symfony\Component\Notifier\Tests\Transport\DummyMessage;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class SmsboxTransportTest extends TransportTestCase
{
    use ClockSensitiveTrait;

    public static function createTransport(?HttpClientInterface $client = null): SmsboxTransport
    {
        return new SmsboxTransport('apikey', Mode::Standard, Strategy::Marketing, null, $client ?? new MockHttpClient());
    }

    public static function toStringProvider(): iterable
    {
        yield ['smsbox://api.smsbox.pro?mode=Standard&strategy=4', self::createTransport()];
    }

    public static function supportedMessagesProvider(): iterable
    {
        yield [new SmsMessage('+33612345678', 'Hello!')];
    }

    public static function unsupportedMessagesProvider(): iterable
    {
        yield [new ChatMessage('Hello!')];
        yield [new DummyMessage()];
    }

    public function testBasicQuerySucceded()
    {
        $message = new SmsMessage('+33612345678', 'Hello!');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.smsbox.pro/1.1/api.php', $url);
            $this->assertSame('dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&mode=Standard&strategy=4', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $transport = $this->createTransport($client);
        $sentMessage = $transport->send($message);

        $this->assertSame('12345678', $sentMessage->getMessageId());
    }

    public function testExpertModeSendsSender()
    {
        $message = new SmsMessage('+33612345678', 'Hello!');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&mode=Expert&strategy=4&origine=SENDER', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $transport = new SmsboxTransport('apikey', Mode::Expert, Strategy::Marketing, 'SENDER', $client);
        $transport->send($message);
    }

    public function testExpertModeFromOptionsSendsSender()
    {
        $message = new SmsMessage('+33612345678', 'Hello!');
        $message->options((new SmsboxOptions())->mode(Mode::Expert)->sender('OPTSENDER'));

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('mode=Expert&dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&strategy=4&origine=OPTSENDER', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $this->createTransport($client)->send($message);
    }

    public function testExpertModeSendsSenderOfMessage()
    {
        $message = new SmsMessage('+33612345678', 'Hello!', 'MSGSENDER');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&mode=Expert&strategy=4&origine=MSGSENDER', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $transport = new SmsboxTransport('apikey', Mode::Expert, Strategy::Marketing, 'SENDER', $client);
        $transport->send($message);
    }

    public function testExpertModeSendsSenderOfOptionsBeforeSenderOfMessage()
    {
        $message = new SmsMessage('+33612345678', 'Hello!', 'MSGSENDER', (new SmsboxOptions())->sender('OPTSENDER'));

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&mode=Expert&strategy=4&origine=OPTSENDER', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $transport = new SmsboxTransport('apikey', Mode::Expert, Strategy::Marketing, 'SENDER', $client);
        $transport->send($message);
    }

    public function testStandardModeDoesNotSendSenderOfMessage()
    {
        $message = new SmsMessage('+33612345678', 'Hello!', 'MSGSENDER');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&mode=Standard&strategy=4', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $this->createTransport($client)->send($message);
    }

    public function testBasicQueryFailed()
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "ERROR 02" (400).');

        $message = new SmsMessage('+33612345678', 'Hello!');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.smsbox.pro/1.1/api.php', $url);
            $this->assertSame('dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&mode=Standard&strategy=4', $request['body']);

            return new MockResponse('ERROR 02');
        });

        $transport = $this->createTransport($client);
        $transport->send($message);
    }

    public function testQuerySuccededWithOptions()
    {
        $message = new SmsMessage('+33612345678', 'Hello!');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.smsbox.pro/1.1/api.php', $url);
            $this->assertSame('max_parts=5&coding=unicode&callback=1&dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&mode=Standard&strategy=4&day_min=1&day_max=3', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $transport = $this->createTransport($client);
        $options = (new SmsboxOptions())
            ->maxParts(5)
            ->coding(Encoding::Unicode)
            ->daysMinMax(Day::Monday, Day::Wednesday)
            ->callback(true);

        $message->options($options);
        $sentMessage = $transport->send($message);

        $this->assertSame('12345678', $sentMessage->getMessageId());
    }

    public function testQueryDateTime()
    {
        self::mockTime('2023-12-26');

        $message = new SmsMessage('+33612345678', 'Hello!');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.smsbox.pro/1.1/api.php', $url);
            $this->assertSame('dest=%2B33612345678&msg=Hello%21&id=1&usage=symfony&mode=Standard&strategy=4&date=05%2F12%2F2025&heure=19%3A00', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $dateTime = \DateTimeImmutable::createFromFormat('d/m/Y H:i', '05/12/2025 18:00', new \DateTimeZone('UTC'));

        $transport = $this->createTransport($client);

        $options = (new SmsboxOptions())
            ->dateTime($dateTime);

        $message->options($options);
        $sentMessage = $transport->send($message);

        $this->assertSame('12345678', $sentMessage->getMessageId());
    }

    public function testQueryVariable()
    {
        $message = new SmsMessage('0612345678', 'Hello %1% %2%');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('POST', $method);
            $this->assertSame('https://api.smsbox.pro/1.1/api.php', $url);
            $this->assertSame('dest=0612345678%3Btye%25d44%25%25d44%25t%3Be%25d59%25%25d44%25fe&msg=Hello+%251%25+%252%25&id=1&usage=symfony&mode=Standard&strategy=4&personnalise=1', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $transport = $this->createTransport($client);

        $options = (new SmsboxOptions())
            ->variable(['tye,,t', 'e;,fe']);

        $message->options($options);
        $sentMessage = $transport->send($message);

        $this->assertSame('12345678', $sentMessage->getMessageId());
    }

    public function testQueryVariableIgnoresNumbersOutsidePlaceholders()
    {
        $message = new SmsMessage('0612345678', 'Order 1234: %1%');

        $client = new MockHttpClient(function (string $method, string $url, $request): ResponseInterface {
            $this->assertSame('dest=0612345678%3Bshipped&msg=Order+1234%3A+%251%25&id=1&usage=symfony&mode=Standard&strategy=4&personnalise=1', $request['body']);

            return new MockResponse('OK 12345678');
        });

        $transport = $this->createTransport($client);
        $message->options((new SmsboxOptions())->variable(['shipped']));

        $this->assertSame('12345678', $transport->send($message)->getMessageId());
    }

    public function testQueryVariableWithoutPlaceholder()
    {
        $transport = $this->createTransport(new MockHttpClient(static fn (): ResponseInterface => new MockResponse()));
        $message = (new SmsMessage('0612345678', 'Hello'))->options((new SmsboxOptions())->variable(['foo']));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected 0 variable, got 1.');

        $transport->send($message);
    }

    public function testSmsboxOptionsInvalidDateTimeAndDate()
    {
        $client = new MockHttpClient(static fn (): ResponseInterface => new MockResponse());

        $dateTime = new \DateTimeImmutable('+1 day');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Either Symfony\Component\Notifier\Bridge\Smsbox\SmsboxOptions::dateTime() or Symfony\Component\Notifier\Bridge\Smsbox\SmsboxOptions::date() and Symfony\Component\Notifier\Bridge\Smsbox\SmsboxOptions::hour() must be called, but not both.");
        $message = new SmsMessage('+33612345678', 'Hello');

        $smsboxOptions = (new SmsboxOptions())
            ->mode(Mode::Expert)
            ->sender('SENDER')
            ->strategy(Strategy::Marketing)
            ->dateTime($dateTime)
            ->date($dateTime->format('d/m/Y'));

        $transport = $this->createTransport($client);

        $message->options($smsboxOptions);
        $transport->send($message);
    }

    public function testSmsboxInvalidPhoneNumber()
    {
        $client = new MockHttpClient(static fn (): ResponseInterface => new MockResponse());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid phone number');
        $message = new SmsMessage('+336123456789000000', 'Hello');

        $smsboxOptions = (new SmsboxOptions())
            ->mode(Mode::Expert)
            ->sender('SENDER')
            ->strategy(Strategy::Marketing);
        $transport = $this->createTransport($client);

        $message->options($smsboxOptions);
        $transport->send($message);
    }

    public function testSendWithErrorResponseThatIsNotJson()
    {
        $transport = self::createTransport(new MockHttpClient(new MockResponse('<h1>Bad gateway</h1>', ['http_code' => 502])));

        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Unable to send the SMS: "<h1>Bad gateway</h1>" (502).');

        $transport->send(new SmsMessage('+33612345678', 'Hello!'));
    }
}
