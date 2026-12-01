<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\GithubDiscussions\Tests;

use Symfony\Component\Notifier\Bridge\GithubDiscussions\GithubDiscussionsTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;

/**
 * @author https://github.com/kevinonthebit
 */
final class GithubDiscussionsTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function createFactory(): GithubDiscussionsTransportFactory
    {
        return new GithubDiscussionsTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield 'Default host.' => [
            'github-discussions://api.github.com/graphql',
            'github-discussions://access_token@default',
        ];

        yield 'Provided host, repository id, and category id.' => [
            'github-discussions://api.custom.ghe.com/graphql?repositoryId=MDEwOlJlcG9zaXRvcnk0NTgwNTg%3D&categoryId=DIC_kwDOAAb9Ss4B-jSg',
            'github-discussions://access_token@api.custom.ghe.com?repositoryId=MDEwOlJlcG9zaXRvcnk0NTgwNTg=&categoryId=DIC_kwDOAAb9Ss4B-jSg',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'github-discussions://access_token@default'];
        yield [false, 'invalid://access_token@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['github-discussions://@default', 'Invalid "github-discussions://default" notifier DSN: Access token is missing.'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['invalid://access_token', 'The "invalid" scheme is not supported; supported schemes for notifier "github-discussions" are: "github-discussions".'];
    }
}
