<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gitlab\Tests;

use Symfony\Component\Notifier\Bridge\Gitlab\GitlabTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;

/**
 * @author https://github.com/kevinonthebit
 */
final class GitlabTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function createFactory(): GitlabTransportFactory
    {
        return new GitlabTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield 'Default host.' => [
            'gitlab://gitlab.com',
            'gitlab://access_token@default',
        ];

        yield 'Provided project ID.' => [
            'gitlab://gitlab.com?project_id=123',
            'gitlab://access_token@default?project_id=123',
        ];

        yield 'Provided host and project URL-encoded path.' => [
            'gitlab://self-managed.com?project_id=foo%2Fbar-baz',
            'gitlab://access_token@self-managed.com?project_id=foo/bar-baz',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'gitlab://access_token@default'];
        yield [false, 'invalid://access_token@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['gitlab://@default', 'Invalid "gitlab://default" notifier DSN: User is not set.'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['invalid://access_token', 'The "invalid" scheme is not supported; supported schemes for notifier "gitlab" are: "gitlab"'];
    }
}
