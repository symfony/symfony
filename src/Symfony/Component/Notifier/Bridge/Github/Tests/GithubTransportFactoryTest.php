<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Github\Tests;

use Symfony\Component\Notifier\Bridge\Github\GithubTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;

/**
 * @author https://github.com/kevinonthebit
 */
final class GithubTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function createFactory(): GithubTransportFactory
    {
        return new GithubTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield 'Default host.' => [
            'github://api.github.com',
            'github://access_token@default',
        ];

        yield 'Provided host, repository, and API version.' => [
            'github://new.github.com?api_version=2026-03-10&repository=foo%2Fbar',
            'github://access_token@new.github.com?repository=foo/bar&api_version=2026-03-10',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'github://access_token@default'];
        yield [false, 'invalid://access_token@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['github://@default', 'Invalid "github://default" notifier DSN: Access token is missing.'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['invalid://access_token', 'The "invalid" scheme is not supported; supported schemes for notifier "github" are: "github"'];
    }
}
