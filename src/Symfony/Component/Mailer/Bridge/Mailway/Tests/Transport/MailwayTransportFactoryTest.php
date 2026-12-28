<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailway\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Bridge\Mailway\Transport\MailwayHttpTransport;
use Symfony\Component\Mailer\Bridge\Mailway\Transport\MailwaySmtpTransport;
use Symfony\Component\Mailer\Bridge\Mailway\Transport\MailwayTransportFactory;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Mailer\Test\IncompleteDsnTestTrait;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;

class MailwayTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function getFactory(): TransportFactoryInterface
    {
        return new MailwayTransportFactory(null, new MockHttpClient(), new NullLogger());
    }

    public static function supportsProvider(): iterable
    {
        yield [
            new Dsn('mailway', 'default'),
            true,
        ];

        yield [
            new Dsn('mailway+https', 'default'),
            true,
        ];

        yield [
            new Dsn('mailway+smtp', 'default'),
            true,
        ];

        yield [
            new Dsn('mailway+api', 'default'),
            false,
        ];
    }

    public static function createProvider(): iterable
    {
        $logger = new NullLogger();

        yield [
            new Dsn('mailway', 'default', self::USER),
            new MailwayHttpTransport(self::USER, new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('mailway+https', 'default', self::USER),
            new MailwayHttpTransport(self::USER, new MockHttpClient(), null, $logger),
        ];

        yield [
            new Dsn('mailway+https', 'example.com', self::USER, null, 8080),
            (new MailwayHttpTransport(self::USER, new MockHttpClient(), null, $logger))->setHost('example.com')->setPort(8080),
        ];

        yield [
            new Dsn('mailway+smtp', 'default', self::USER, self::PASSWORD),
            new MailwaySmtpTransport(self::USER, self::PASSWORD, null, null, null, $logger),
        ];

        yield [
            new Dsn('mailway+smtp', 'smtp.mailway.dev', self::USER, self::PASSWORD, 587),
            new MailwaySmtpTransport(self::USER, self::PASSWORD, 'smtp.mailway.dev', 587, null, $logger),
        ];

        yield [
            new Dsn('mailway+https', 'default', self::USER, null, null, ['region' => 'eu', 'sandbox' => 'true']),
            new MailwayHttpTransport(self::USER, new MockHttpClient(), null, $logger, 'eu', true),
        ];

        yield [
            new Dsn('mailway+smtp', 'default', self::USER, self::PASSWORD, null, ['region' => 'eu', 'sandbox' => 'true']),
            new MailwaySmtpTransport(self::USER, self::PASSWORD, null, null, null, $logger, 'eu', true),
        ];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield [
            new Dsn('mailway+foo', 'default', self::USER),
            'The "mailway+foo" scheme is not supported; supported schemes for mailer "mailway" are: "mailway", "mailway+https", "mailway+smtp".',
        ];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield [new Dsn('mailway', 'default')];
        yield [new Dsn('mailway+https', 'default')];
        yield [new Dsn('mailway+smtp', 'default')];
        yield [new Dsn('mailway+smtp', 'default', self::USER)];
    }

    #[DataProvider('getOptionsThatSelectTheHost')]
    public function testOptionsThatSelectTheHostAreRefusedWithAnotherHost(array $options)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The "region" and "sandbox" options of a Mailway DSN require the "default" host.');

        $this->getFactory()->create(new Dsn('mailway+smtp', 'smtp.mailway.net', self::USER, self::PASSWORD, null, $options));
    }

    public static function getOptionsThatSelectTheHost(): iterable
    {
        yield [['region' => 'eu']];
        yield [['sandbox' => 'true']];
    }

    #[DataProvider('getInvalidOptions')]
    public function testInvalidOptionsAreRefused(string $dsn, string $message)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->getFactory()->create(Dsn::fromString($dsn));
    }

    public static function getInvalidOptions(): iterable
    {
        yield 'typing error' => ['mailway+smtp://USERNAME:PASSWORD@default?sandbox=ture', 'The "sandbox" option of a Mailway DSN must be "true" or "false".'];
        yield 'empty sandbox' => ['mailway+smtp://USERNAME:PASSWORD@default?sandbox=', 'The "sandbox" option of a Mailway DSN must be "true" or "false".'];
        yield 'blank sandbox' => ['mailway+smtp://USERNAME:PASSWORD@default?sandbox=%20', 'The "sandbox" option of a Mailway DSN must be "true" or "false".'];
        yield 'list of sandboxes' => ['mailway+smtp://USERNAME:PASSWORD@default?sandbox[]=true', 'The "sandbox" option of a Mailway DSN must be "true" or "false".'];
        yield 'empty region' => ['mailway+https://API_KEY@default?region=', 'The "region" option of a Mailway DSN must be the name of a region, such as "eu".'];
        yield 'region with a slash' => ['mailway+https://API_KEY@default?region=eu%2F', 'The "region" option of a Mailway DSN must be the name of a region, such as "eu".'];
        yield 'zero as region' => ['mailway+https://API_KEY@default?region=0', 'The "region" option of a Mailway DSN must be the name of a region, such as "eu".'];
        yield 'list of regions' => ['mailway+https://API_KEY@default?region[]=eu', 'The "region" option of a Mailway DSN must be the name of a region, such as "eu".'];
    }

    public function testTheSandboxCanBeTurnedOff()
    {
        $this->assertSame('smtps://smtp.mailway.net', (string) $this->getFactory()->create(Dsn::fromString('mailway+smtp://USERNAME:PASSWORD@default?sandbox=false')));
    }

    public function testRequireTlsOption()
    {
        $factory = $this->getFactory();

        $this->assertTrue($factory->create(new Dsn('mailway+smtp', 'default', self::USER, self::PASSWORD, 587))->isTlsRequired());
        $this->assertFalse($factory->create(new Dsn('mailway+smtp', 'default', self::USER, self::PASSWORD, 587, ['require_tls' => 'false']))->isTlsRequired());
    }
}
