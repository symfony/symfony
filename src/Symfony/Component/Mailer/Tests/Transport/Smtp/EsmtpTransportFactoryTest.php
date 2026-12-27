<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests\Transport\Smtp;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransportFactory;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;

class EsmtpTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    public function getFactory(): TransportFactoryInterface
    {
        return new EsmtpTransportFactory(null, new MockHttpClient(), new NullLogger());
    }

    public function testConnectsToUnixSocket()
    {
        if (!\in_array('unix', stream_get_transports(), true)) {
            $this->markTestSkipped('The Unix socket transport is not available.');
        }

        $path = tempnam(sys_get_temp_dir(), 'smtp');
        unlink($path);
        $listener = stream_socket_server('unix://'.$path);
        $peer = $stream = null;

        try {
            $dsn = 'smtp://localhost?unix_socket='.rawurlencode($path);
            $transport = $this->getFactory()->create(Dsn::fromString($dsn.'&timeout=1'));
            $stream = $transport->getStream();
            $stream->initialize();
            $peer = stream_socket_accept($listener, 1);
            $this->assertIsResource($peer);
            stream_set_timeout($peer, 1);

            fwrite($peer, "220 ready\r\n");
            $this->assertSame("220 ready\r\n", $stream->readLine());
            $stream->write("EHLO localhost\r\n");
            $this->assertSame("EHLO localhost\r\n", fgets($peer));
            $this->assertFalse($transport->isAutoTls());
            $this->assertFalse($stream->isTLS());
            $this->assertSame('smtp://localhost?unix_socket='.$path, (string) $transport);
        } finally {
            $stream?->terminate();
            if (\is_resource($peer)) {
                fclose($peer);
            }
            fclose($listener);
            unlink($path);
        }
    }

    #[DataProvider('provideInvalidUnixSocketDsns')]
    public function testRejectsInvalidUnixSocketDsns(string $dsn, string $message)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->getFactory()->create(Dsn::fromString($dsn));
    }

    public static function provideInvalidUnixSocketDsns(): iterable
    {
        yield 'array path' => ['smtp://localhost?unix_socket[]=/var/run/smtp.sock', 'The "unix_socket" option must be a valid socket path.'];
        yield 'null byte' => ['smtp://localhost?unix_socket=/var/run/smtp%00.sock', 'The "unix_socket" option must be a valid socket path.'];
        yield 'implicit TLS' => ['smtps://localhost?unix_socket=/var/run/smtp.sock', 'The "unix_socket" option cannot be used with "smtps" or "require_tls".'];
        yield 'required TLS' => ['smtp://localhost?unix_socket=/var/run/smtp.sock&require_tls=true', 'The "unix_socket" option cannot be used with "smtps" or "require_tls".'];
        yield 'port' => ['smtp://localhost:25?unix_socket=/var/run/smtp.sock', 'The "unix_socket" option cannot be used with a port.'];
        yield 'source IP' => ['smtp://localhost?unix_socket=/var/run/smtp.sock&source_ip=127.0.0.1', 'The "unix_socket" option cannot be used with "source_ip".'];
        yield 'automatic STARTTLS' => ['smtp://localhost?unix_socket=/var/run/smtp.sock&auto_tls=true', 'The "unix_socket" option cannot be used with "auto_tls" enabled.'];
    }

    public function testAcceptsUnixSocketWithAutoTlsDisabled()
    {
        $transport = $this->getFactory()->create(Dsn::fromString('smtp://localhost?unix_socket=/var/run/smtp.sock&auto_tls=false&source_ip='));

        $this->assertFalse($transport->isAutoTls());
        $this->assertSame('/var/run/smtp.sock', $transport->getStream()->getUnixSocket());
    }

    public static function supportsProvider(): iterable
    {
        yield [
            new Dsn('smtp', 'example.com'),
            true,
        ];

        yield [
            new Dsn('smtps', 'example.com'),
            true,
        ];

        yield [
            new Dsn('api', 'example.com'),
            false,
        ];
    }

    public static function createProvider(): iterable
    {
        $logger = new NullLogger();

        $transport = new EsmtpTransport('localhost', 25, false, null, $logger);

        yield 'empty Unix socket' => [
            Dsn::fromString('smtp://localhost?unix_socket='),
            $transport,
        ];

        yield [
            new Dsn('smtp', 'localhost'),
            $transport,
        ];

        yield [
            Dsn::fromString('smtp://localhost?auto_tls='),
            $transport,
        ];

        $transport = new EsmtpTransport('localhost', 25, false, null, $logger);
        $transport->setUsername('0');
        $transport->setPassword('0');

        yield [
            Dsn::fromString('smtp://0:0@localhost'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 99, true, null, $logger);
        $transport->setUsername(self::USER);
        $transport->setPassword(self::PASSWORD);

        yield [
            new Dsn('smtps', 'example.com', self::USER, self::PASSWORD, 99),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);

        yield [
            new Dsn('smtps', 'example.com'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);

        yield [
            new Dsn('smtps', 'example.com', '', '', 465),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        /** @var SocketStream $stream */
        $stream = $transport->getStream();
        $streamOptions = $stream->getStreamOptions();
        $streamOptions['ssl']['verify_peer'] = false;
        $streamOptions['ssl']['verify_peer_name'] = false;
        $stream->setStreamOptions($streamOptions);

        yield [
            new Dsn('smtps', 'example.com', '', '', 465, ['verify_peer' => false]),
            $transport,
        ];

        yield [
            new Dsn('smtps', 'example.com', '', '', 465, ['verify_peer' => 'false']),
            $transport,
        ];

        yield [
            Dsn::fromString('smtps://:@example.com?verify_peer=0'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);

        yield [
            Dsn::fromString('smtps://:@example.com?verify_peer='),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        /** @var SocketStream $stream */
        $stream = $transport->getStream();
        $streamOptions = $stream->getStreamOptions();
        $streamOptions['ssl']['peer_fingerprint'] = '6A1CF3B08D175A284C30BC10DE19162307C7286E';
        $stream->setStreamOptions($streamOptions);

        yield [
            new Dsn('smtps', 'example.com', '', '', 465, ['peer_fingerprint' => '6A1CF3B08D175A284C30BC10DE19162307C7286E']),
            $transport,
        ];

        yield [
            Dsn::fromString('smtps://:@example.com?peer_fingerprint=6A1CF3B08D175A284C30BC10DE19162307C7286E'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        $transport->setLocalDomain('example.com');

        yield [
            new Dsn('smtps', 'example.com', '', '', 465, ['local_domain' => 'example.com']),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        $transport->setMaxPerSecond(2.0);

        yield [
            new Dsn('smtps', 'example.com', '', '', 465, ['max_per_second' => '2']),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        $transport->setRestartThreshold(10, 1);

        yield [
            new Dsn('smtps', 'example.com', '', '', 465, ['restart_threshold' => '10', 'restart_threshold_sleep' => '1']),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        $transport->setPingThreshold(10);

        yield [
            new Dsn('smtps', 'example.com', '', '', 465, ['ping_threshold' => '10']),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        $transport->getStream()->setTimeout(10.0);

        yield [
            Dsn::fromString('smtps://:@example.com:465?timeout=10'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 25, false, null, $logger);
        $transport->getStream()->setTimeout(2.5);

        yield [
            Dsn::fromString('smtp://:@example.com:25?timeout=2.5'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 25, false, null, $logger);
        $transport->setAutoTls(false);

        yield [
            new Dsn('smtp', 'example.com', '', '', 25, ['auto_tls' => false]),
            $transport,
        ];
        yield [
            new Dsn('smtp', 'example.com', '', '', 0, ['auto_tls' => false]),
            $transport,
        ];
        yield [
            Dsn::fromString('smtp://:@example.com?auto_tls=false'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, false, null, $logger);
        $transport->setAutoTls(false);
        yield [
            Dsn::fromString('smtp://:@example.com:465?auto_tls=false'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        $transport->getStream()->setSourceIp('0.0.0.0');
        yield [
            Dsn::fromString('smtps://:@example.com:465?source_ip=0.0.0.0'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        $transport->getStream()->setSourceIp('[2606:4700:20::681a:5fb]');
        yield [
            Dsn::fromString('smtps://:@example.com:465?source_ip=[2606:4700:20::681a:5fb]'),
            $transport,
        ];

        $transport = new EsmtpTransport('example.com', 465, true, null, $logger);
        $transport->setRequireTls(true);

        yield [
            new Dsn('smtps', 'example.com', '', '', 465, ['require_tls' => true]),
            $transport,
        ];
        yield [
            Dsn::fromString('smtps://:@example.com?require_tls=true'),
            $transport,
        ];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield [new Dsn('null', '')];
    }

    #[DataProvider('invalidTimeoutProvider')]
    public function testInvalidTimeout(string $timeout)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "timeout" option is not valid: it must be a positive number of seconds, "%s" given.', $timeout));

        $this->getFactory()->create(Dsn::fromString('smtp://example.com?timeout='.$timeout));
    }

    public static function invalidTimeoutProvider(): iterable
    {
        yield ['0'];
        yield ['-1'];
        yield ['abc'];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testNonBooleanVerifyPeerOption()
    {
        $this->expectUserDeprecationMessage('Since symfony/mailer 8.2: Value "ture" of the "verify_peer" DSN option is not a boolean; reading it as false is deprecated and will throw in 9.0.');

        $transport = $this->getFactory()->create(Dsn::fromString('smtps://example.com?verify_peer=ture'));

        $this->assertFalse($transport->getStream()->getStreamOptions()['ssl']['verify_peer']);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testNonBooleanAutoTlsOption()
    {
        $this->expectUserDeprecationMessage('Since symfony/mailer 8.2: Value "ture" of the "auto_tls" DSN option is not a boolean; reading it as false is deprecated and will throw in 9.0.');

        $transport = $this->getFactory()->create(Dsn::fromString('smtp://example.com?auto_tls=ture'));

        $this->assertFalse($transport->isAutoTls());
    }
}
