<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sequenzy\Tests\Transport;

use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Bridge\Sequenzy\Transport\SequenzyApiTransport;
use Symfony\Component\Mailer\Bridge\Sequenzy\Transport\SequenzySmtpTransport;
use Symfony\Component\Mailer\Bridge\Sequenzy\Transport\SequenzyTransportFactory;
use Symfony\Component\Mailer\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Mailer\Test\IncompleteDsnTestTrait;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;

class SequenzyTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function getFactory(): TransportFactoryInterface
    {
        return new SequenzyTransportFactory(null, new MockHttpClient(), new NullLogger());
    }

    public static function supportsProvider(): iterable
    {
        yield [
            new Dsn('sequenzy', 'default'),
            true,
        ];

        yield [
            new Dsn('sequenzy+api', 'default'),
            true,
        ];

        yield [
            new Dsn('sequenzy+smtp', 'default'),
            true,
        ];

        yield [
            new Dsn('sequenzy+smtps', 'default'),
            true,
        ];
    }

    public static function createProvider(): iterable
    {
        $logger = new NullLogger();

        yield [
            new Dsn('sequenzy', 'default', self::USER),
            new SequenzyApiTransport(self::USER, new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('sequenzy+api', 'default', self::USER),
            new SequenzyApiTransport(self::USER, new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('sequenzy+api', 'api.custom.example', self::USER),
            (new SequenzyApiTransport(self::USER, new MockHttpClient(), null, $logger))->setHost('api.custom.example'),
        ];

        yield [
            new Dsn('sequenzy+api', 'example.com', self::USER, null, 8080),
            (new SequenzyApiTransport(self::USER, new MockHttpClient(), null, $logger))->setHost('example.com')->setPort(8080),
        ];

        yield [
            new Dsn('sequenzy+smtp', 'default', self::USER),
            new SequenzySmtpTransport(self::USER, null, null, null, null, $logger),
        ];

        yield [
            new Dsn('sequenzy+smtps', 'default', self::USER),
            new SequenzySmtpTransport(self::USER, null, null, true, null, $logger),
        ];

        yield [
            new Dsn('sequenzy+smtp', 'smtp.custom.example', self::USER),
            new SequenzySmtpTransport(self::USER, 'smtp.custom.example', null, null, null, $logger),
        ];

        yield 'a port of your own' => [
            new Dsn('sequenzy+smtp', 'default', self::USER, null, 2525),
            new SequenzySmtpTransport(self::USER, null, 2525, null, null, $logger),
        ];

        yield 'port 465 on the plain scheme is TLS from the start' => [
            new Dsn('sequenzy+smtp', 'default', self::USER, null, 465),
            new SequenzySmtpTransport(self::USER, null, 465, null, null, $logger),
        ];

        yield 'a port of your own with TLS from the start' => [
            new Dsn('sequenzy+smtps', 'smtp.custom.example', self::USER, null, 2465),
            new SequenzySmtpTransport(self::USER, 'smtp.custom.example', 2465, true, null, $logger),
        ];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield [
            new Dsn('sequenzy+foo', 'default', self::USER),
            'The "sequenzy+foo" scheme is not supported; supported schemes for mailer "sequenzy" are: "sequenzy", "sequenzy+api", "sequenzy+smtp", "sequenzy+smtps".',
        ];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield [new Dsn('sequenzy', 'default')];
        yield [new Dsn('sequenzy+api', 'default')];
        yield [new Dsn('sequenzy+smtp', 'default')];
        yield [new Dsn('sequenzy+smtps', 'default')];
    }

    public function testSmtpTransportRequiresTls()
    {
        $factory = $this->getFactory();

        foreach (['sequenzy+smtp', 'sequenzy+smtps'] as $scheme) {
            $this->assertTrue($factory->create(new Dsn($scheme, 'default', self::USER))->isTlsRequired());
        }

        $this->assertFalse($factory->create(new Dsn('sequenzy+smtp', 'default', self::USER, null, null, ['require_tls' => 'false']))->isTlsRequired());
    }
}
