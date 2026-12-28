<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\FarazSms\Tests;

use Symfony\Component\Notifier\Bridge\FarazSms\FarazSmsTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;
use Symfony\Component\Notifier\Test\MissingRequiredOptionTestTrait;

final class FarazSmsTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;
    use MissingRequiredOptionTestTrait;

    public function createFactory(): FarazSmsTransportFactory
    {
        return new FarazSmsTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield [
            'farazsms://api.farazsms.com?from=90008361',
            'farazsms://apiKey@default?from=90008361',
        ];

        yield [
            'farazsms://host.test?from=3000505',
            'farazsms://apiKey@host.test?from=3000505',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'farazsms://apiKey@default?from=90008361'];
        yield [false, 'somethingElse://apiKey@default?from=90008361'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://apiKey@default?from=90008361'];
        yield ['somethingElse://apiKey@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['farazsms://default?from=90008361'];
    }

    public static function missingRequiredOptionProvider(): iterable
    {
        yield ['farazsms://apiKey@default'];
    }
}
