<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Tests\Transport;

use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Bridge\Teneo\Transport\TeneoHttpTransport;
use Symfony\Component\Mailer\Bridge\Teneo\Transport\TeneoSmtpTransport;
use Symfony\Component\Mailer\Bridge\Teneo\Transport\TeneoTransportFactory;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Mailer\Test\IncompleteDsnTestTrait;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;

class TeneoTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    private const LOGIN = 'mailclass-orders@tlsrelay.teneo.be';

    public function getFactory(): TransportFactoryInterface
    {
        return new TeneoTransportFactory(null, new MockHttpClient(), new NullLogger());
    }

    public static function supportsProvider(): iterable
    {
        yield [new Dsn('teneo', 'default'), true];
        yield [new Dsn('teneo+smtp', 'default'), true];
        yield [new Dsn('teneo+https', 'default'), true];
        yield [new Dsn('teneo+https', 'example.com'), true];
        yield [new Dsn('teneo+api', 'default'), false];
        yield [new Dsn('smtp', 'default'), false];
    }

    public static function createProvider(): iterable
    {
        $logger = new NullLogger();

        yield [
            new Dsn('teneo', 'default', 'orders', self::PASSWORD),
            new TeneoSmtpTransport(self::LOGIN, self::PASSWORD, null, $logger),
        ];

        yield [
            new Dsn('teneo+smtp', 'default', 'orders', self::PASSWORD),
            new TeneoSmtpTransport(self::LOGIN, self::PASSWORD, null, $logger),
        ];

        yield [
            new Dsn('teneo+smtp', 'default', self::LOGIN, self::PASSWORD),
            new TeneoSmtpTransport(self::LOGIN, self::PASSWORD, null, $logger),
        ];

        yield [
            new Dsn('teneo+https', 'default', 'orders', self::PASSWORD),
            new TeneoHttpTransport(self::LOGIN, self::PASSWORD, 'orders', new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('teneo+https', 'default', self::LOGIN, self::PASSWORD),
            new TeneoHttpTransport(self::LOGIN, self::PASSWORD, null, new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('teneo+https', 'default', 'mailclass-Orders@example.org', self::PASSWORD),
            new TeneoHttpTransport('mailclass-Orders@example.org', self::PASSWORD, 'Orders', new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('teneo+https', 'default', self::LOGIN, self::PASSWORD, null, ['mailclass' => 'billing']),
            new TeneoHttpTransport(self::LOGIN, self::PASSWORD, 'billing', new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('teneo+https', 'default', 'orders', self::PASSWORD, null, ['mailclass' => 'billing']),
            new TeneoHttpTransport(self::LOGIN, self::PASSWORD, 'billing', new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('teneo+https', 'example.com', 'orders', self::PASSWORD, 8080),
            (new TeneoHttpTransport(self::LOGIN, self::PASSWORD, 'orders', new MockHttpClient(), null, $logger))->setHost('example.com')->setPort(8080),
        ];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield [
            new Dsn('teneo+foo', 'default', self::USER, self::PASSWORD),
            'The "teneo+foo" scheme is not supported; supported schemes for mailer "teneo" are: "teneo", "teneo+smtp", "teneo+https".',
        ];

        yield [
            new Dsn('teneo+api', 'default', self::USER, self::PASSWORD),
            'The "teneo+api" scheme is not supported; supported schemes for mailer "teneo" are: "teneo", "teneo+smtp", "teneo+https".',
        ];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield [new Dsn('teneo', 'default')];
        yield [new Dsn('teneo', 'default', self::USER)];
        yield [new Dsn('teneo+smtp', 'default', self::USER)];
        yield [new Dsn('teneo+https', 'default')];
        yield [new Dsn('teneo+https', 'default', self::USER)];
    }

    public function testSmtpTransportRequiresTls()
    {
        $factory = $this->getFactory();

        foreach (['teneo', 'teneo+smtp'] as $scheme) {
            $this->assertTrue($factory->create(new Dsn($scheme, 'default', 'orders', self::PASSWORD))->isTlsRequired());
        }

        $this->assertFalse($factory->create(new Dsn('teneo+smtp', 'default', 'orders', self::PASSWORD, null, ['require_tls' => 'false']))->isTlsRequired());
    }

    public function testTheLoginIsReadFromAnEncodedDsn()
    {
        $dsn = Dsn::fromString('teneo+https://mailclass-orders%40tlsrelay.teneo.be:pass@default');

        $this->assertSame(self::LOGIN, $dsn->getUser());
        $this->assertEquals(
            new TeneoHttpTransport(self::LOGIN, 'pass', null, new MockHttpClient(), null, new NullLogger()),
            $this->getFactory()->create($dsn),
        );
    }

    public function testTheMailClassOptionIsReadFromTheDsn()
    {
        $dsn = Dsn::fromString('teneo+https://other%40example.org:pass@default?mailclass=orders');

        $this->assertEquals(
            new TeneoHttpTransport('other@example.org', 'pass', 'orders', new MockHttpClient(), null, new NullLogger()),
            $this->getFactory()->create($dsn),
        );
    }

    public function testAHttpsLoginWithoutAMailClassIsRefused()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The Teneo mail class cannot be derived from the login, set the "mailclass" option.');

        $this->getFactory()->create(new Dsn('teneo+https', 'default', 'other@example.org', self::PASSWORD));
    }

    public function testASmtpLoginWithoutAMailClassIsKept()
    {
        $transport = $this->getFactory()->create(new Dsn('teneo+smtp', 'default', 'other@example.org', self::PASSWORD));

        $this->assertSame('other@example.org', $transport->getUsername());
    }
}
