<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Wayvz\Tests;

use Symfony\Component\Notifier\Bridge\Wayvz\WayvzTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;
use Symfony\Component\Notifier\Test\MissingRequiredOptionTestTrait;

final class WayvzTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;
    use MissingRequiredOptionTestTrait;

    public function createFactory(): WayvzTransportFactory
    {
        return new WayvzTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield [
            'wayvz://api.wayvzgroup.com?from=WAYVZ',
            'wayvz://sk_test_key@default?from=WAYVZ',
        ];

        yield [
            'wayvz://host.test?from=WAYVZ',
            'wayvz://sk_test_key@host.test?from=WAYVZ',
        ];

        yield [
            'wayvz://host.test:8080?from=971501234567',
            'wayvz://sk_test_key@host.test:8080?from=971501234567',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'wayvz://sk_test_key@default?from=WAYVZ'];
        yield [false, 'somethingElse://sk_test_key@default?from=WAYVZ'];
    }

    public static function missingRequiredOptionProvider(): iterable
    {
        yield 'missing option: from' => ['wayvz://sk_test_key@default'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://sk_test_key@default?from=WAYVZ'];
        yield ['somethingElse://sk_test_key@default']; // missing "from" option
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['wayvz://default?from=WAYVZ'];
    }
}
