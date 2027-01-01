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

use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Mailer\Bridge\Galantis\Transport\GalantisApiTransport;
use Symfony\Component\Mailer\Bridge\Galantis\Transport\GalantisTransportFactory;
use Symfony\Component\Mailer\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Mailer\Test\IncompleteDsnTestTrait;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportFactoryInterface;

class GalantisTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function getFactory(): TransportFactoryInterface
    {
        return new GalantisTransportFactory(null, new MockHttpClient(), new NullLogger());
    }

    public static function supportsProvider(): iterable
    {
        yield [new Dsn('galantis', 'default'), true];
        yield [new Dsn('galantis+api', 'default'), true];
        yield [new Dsn('galantis+smtp', 'default'), false];
        yield [new Dsn('galantis+api', 'example.com'), true];
        yield [new Dsn('galantis+https', 'default'), false];
        yield [new Dsn('smtp', 'default'), false];
    }

    public static function createProvider(): iterable
    {
        $client = new MockHttpClient();
        $logger = new NullLogger();

        yield [new Dsn('galantis', 'default', self::USER), new GalantisApiTransport(self::USER, null, $client, null, $logger)];
        yield [new Dsn('galantis+api', 'default', self::USER, null, null, ['category' => 'transactional']), new GalantisApiTransport(self::USER, 'transactional', $client, null, $logger)];
        yield [new Dsn('galantis+api', 'example.com', self::USER, null, 8080), (new GalantisApiTransport(self::USER, null, $client, null, $logger))->setHost('example.com')->setPort(8080)];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield [new Dsn('galantis+foo', 'default', self::USER), 'The "galantis+foo" scheme is not supported; supported schemes for mailer "galantis" are: "galantis", "galantis+api".'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield 'no key' => [new Dsn('galantis+api', 'default')];
    }
}
