<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Bridge\SendPulse\Transport\SendPulseApiTransport;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\FailoverTransport;
use Symfony\Component\Mailer\Transport\RoundRobinTransport;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

class TransportTest extends TestCase
{
    #[DataProvider('fromStringProvider')]
    public function testFromString(string $dsn, TransportInterface $transport)
    {
        $transportFactory = new Transport([new DummyTransportFactory()]);

        $this->assertEquals($transport, $transportFactory->fromString($dsn));
    }

    public static function fromStringProvider(): iterable
    {
        $transportA = new DummyTransport('a');
        $transportB = new DummyTransport('b');

        yield 'simple transport' => [
            'dummy://a',
            $transportA,
        ];

        yield 'failover transport' => [
            'failover(dummy://a dummy://b)',
            new FailoverTransport([$transportA, $transportB]),
        ];

        yield 'round robin transport' => [
            'roundrobin(dummy://a dummy://b)',
            new RoundRobinTransport([$transportA, $transportB]),
        ];

        yield 'mixed transport' => [
            'roundrobin(dummy://a failover(dummy://b dummy://a) dummy://b)',
            new RoundRobinTransport([$transportA, new FailoverTransport([$transportB, $transportA]), $transportB]),
        ];

        yield 'round robin transport with retry period' => [
            'roundrobin(dummy://a dummy://b)?retry_period=15',
            new RoundRobinTransport([$transportA, $transportB], 15),
        ];

        yield 'nested transport with retry period, followed by another transport' => [
            'failover(roundrobin(dummy://a dummy://b)?retry_period=5 dummy://a)',
            new FailoverTransport([new RoundRobinTransport([$transportA, $transportB], 5), $transportA]),
        ];

        yield 'nested and outer transports with retry periods' => [
            'failover(roundrobin(dummy://a dummy://b)?retry_period=5 dummy://b)?retry_period=15',
            new FailoverTransport([new RoundRobinTransport([$transportA, $transportB], 5), $transportB], 15),
        ];

        yield 'failover transport without retrying unconfirmed deliveries' => [
            'failover(dummy://a dummy://b)?retry_unconfirmed=0',
            new FailoverTransport([$transportA, $transportB], 60, new NullLogger(), false),
        ];

        yield 'round robin transport with all options' => [
            'roundrobin(dummy://a dummy://b)?retry_unconfirmed=false&retry_period=15',
            new RoundRobinTransport([$transportA, $transportB], 15, new NullLogger(), false),
        ];

        yield 'nested transport with all options, followed by another transport' => [
            'failover(roundrobin(dummy://a dummy://b)?retry_period=5&retry_unconfirmed=0 dummy://a)?retry_unconfirmed=1',
            new FailoverTransport([new RoundRobinTransport([$transportA, $transportB], 5, new NullLogger(), false), $transportA]),
        ];
    }

    #[DataProvider('fromDsnProvider')]
    public function testFromDsn(string $dsn, TransportInterface $transport)
    {
        $this->assertEquals($transport, Transport::fromDsn($dsn));
    }

    public static function fromDsnProvider(): iterable
    {
        yield 'multiple transports' => [
            'failover(smtp://a smtp://b)',
            new FailoverTransport([new Transport\Smtp\EsmtpTransport('a'), new Transport\Smtp\EsmtpTransport('b')]),
        ];
    }

    public function testFromDsnCreatesTheSendPulseApiTransportWithoutHttpRequest()
    {
        $client = new MockHttpClient([]);

        $this->assertInstanceOf(SendPulseApiTransport::class, Transport::fromDsn('sendpulse+api://api-key@default', null, $client));
        $this->assertSame(0, $client->getRequestsCount());
    }

    #[DataProvider('fromWrongStringProvider')]
    public function testFromWrongString(string $dsn, string $error)
    {
        $transportFactory = new Transport([new DummyTransportFactory()]);

        $this->expectExceptionMessage($error);
        $this->expectException(InvalidArgumentException::class);
        $transportFactory->fromString($dsn);
    }

    public static function fromWrongStringProvider(): iterable
    {
        yield 'garbage at the end' => ['dummy://a some garbage here', 'The mailer DSN has some garbage at the end.'];

        yield 'not a valid DSN' => ['something not a dsn', 'The mailer DSN must contain a scheme.'];

        yield 'failover not closed' => ['failover(dummy://a', 'The mailer DSN must contain a scheme.'];

        yield 'unknown failover option' => ['failover(dummy://a dummy://b)?foo=1', 'The mailer DSN has some garbage at the end.'];

        yield 'not a boolean' => ['failover(dummy://a dummy://b)?retry_unconfirmed=maybe', 'The "retry_unconfirmed" option of the "failover" mailer DSN must be a boolean.'];

        yield 'not a valid keyword' => ['foobar(dummy://a)', 'The "foobar" keyword is not valid (valid ones are "failover", "roundrobin")'];
    }

    #[AllowMockObjectsWithoutExpectations]
    public function testSetsRateLimiter()
    {
        $rateLimiterFactory = $this->createStub(RateLimiterFactoryInterface::class);

        $rateLimiterLocator = $this->createMock(ServiceProviderInterface::class);
        $rateLimiterLocator
            ->expects($this->exactly(2))
            ->method('get')
            ->willReturnCallback(static function (string $name) use ($rateLimiterFactory): ?RateLimiterFactoryInterface {
                return match ($name) {
                    'foobar' => $rateLimiterFactory,
                    default => null,
                };
            })
        ;

        $transportFactory = $this->createMock(TransportFactoryInterface::class);
        $transportFactory
            ->expects($this->exactly(2))
            ->method('supports')
            ->willReturn(true)
        ;

        $transportFactory
            ->expects($this->exactly(2))
            ->method('create')
            ->willReturnCallback(function (Dsn $dsn) use ($rateLimiterFactory): TransportInterface {
                $transport = $this->createMock(AbstractTransport::class);

                if ('a' === $dsn->getHost()) {
                    $transport
                        ->expects($this->once())
                        ->method('setRateLimiterFactory')
                        ->with($rateLimiterFactory)
                    ;
                }

                return $transport;
            })
        ;

        $transportFactory = new Transport([$transportFactory], $rateLimiterLocator);
        $transportFactory->fromStrings([
            'foobar' => 'dummy://a',
            'moobar' => 'dummy://b',
        ]);
    }
}

class DummyTransport implements TransportInterface
{
    private string $host;

    public function __construct(string $host)
    {
        $this->host = $host;
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        throw new \BadMethodCallException('This method newer should be called.');
    }

    public function __toString(): string
    {
        return 'dummy://local';
    }
}

class DummyTransportFactory implements TransportFactoryInterface
{
    public function create(Dsn $dsn): TransportInterface
    {
        return new DummyTransport($dsn->getHost());
    }

    public function supports(Dsn $dsn): bool
    {
        return 'dummy' === $dsn->getScheme();
    }
}
