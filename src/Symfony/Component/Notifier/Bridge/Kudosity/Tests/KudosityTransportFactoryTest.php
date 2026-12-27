<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Kudosity\Tests;

use Symfony\Component\Notifier\Bridge\Kudosity\KudosityTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;
use Symfony\Component\Notifier\Test\MissingRequiredOptionTestTrait;

final class KudosityTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;
    use MissingRequiredOptionTestTrait;

    public function createFactory(): KudosityTransportFactory
    {
        return new KudosityTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield [
            'kudosity://api.transmitmessage.com?from=61400000000',
            'kudosity://apiKey@default?from=61400000000',
        ];

        yield [
            'kudosity://host.test?from=Symfony',
            'kudosity://apiKey@host.test?from=Symfony',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'kudosity://apiKey@default?from=61400000000'];
        yield [false, 'somethingElse://apiKey@default?from=61400000000'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://apiKey@default?from=61400000000'];
        yield ['somethingElse://apiKey@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['kudosity://default?from=61400000000'];
    }

    public static function missingRequiredOptionProvider(): iterable
    {
        yield ['kudosity://apiKey@default'];
    }
}
