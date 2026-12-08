<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Trello\Tests;

use Symfony\Component\Notifier\Bridge\Trello\TrelloTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;

/**
 * @author https://github.com/kevinonthebit
 */
final class TrelloTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function createFactory(): TrelloTransportFactory
    {
        return new TrelloTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield 'No list ID.' => [
            'trello://api.trello.com',
            'trello://api_key:token@default',
        ];

        yield 'Provided list ID.' => [
            'trello://api.trello.com?id_list=a1b2c3',
            'trello://api_key:token@default?id_list=a1b2c3',
        ];

        yield 'Custom host and port.' => [
            'trello://example.com:8080',
            'trello://api_key:token@example.com:8080',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'trello://api_key:token@default'];
        yield [false, 'invalid://api_key:token@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['trello://:token@default', 'Invalid "trello://default" notifier DSN: User is not set.'];
        yield ['trello://api_key:@default', 'Invalid "trello://default" notifier DSN: Password is not set.'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['invalid://api_key:token@default', 'The "invalid" scheme is not supported; supported schemes for notifier "trello" are: "trello"'];
    }
}
