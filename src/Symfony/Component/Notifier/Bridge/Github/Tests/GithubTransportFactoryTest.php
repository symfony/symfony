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
        yield 'Discussion: default host.' => [
            'github://api.github.com/graphql',
            'github://access_token@default?type=discussion',
        ];

        yield 'Discussion: provided host, repository id, and category id.' => [
            'github://api.custom.ghe.com/graphql?repository_id=MDEwOlJlcG9zaXRvcnk0NTgwNTg%3D&category_id=DIC_kwDOAAb9Ss4B-jSg',
            'github://access_token@api.custom.ghe.com?type=discussion&repository_id=MDEwOlJlcG9zaXRvcnk0NTgwNTg=&category_id=DIC_kwDOAAb9Ss4B-jSg',
        ];

        yield 'Issue: default type and host.' => [
            'github://api.github.com',
            'github://access_token@default',
        ];

        yield 'Issue: default type, provided host, repository, and API version.' => [
            'github://new.github.com?api_version=2026-03-10&repository=foo%2Fbar',
            'github://access_token@new.github.com?repository=foo/bar&api_version=2026-03-10',
        ];

        yield 'Issue: provided type, host, repository, and API version.' => [
            'github://new.github.com?api_version=2026-03-10&repository=foo%2Fbar',
            'github://access_token@new.github.com?type=issue&repository=foo/bar&api_version=2026-03-10',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'github://access_token@default'];
        yield [false, 'invalid://access_token@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['github://@default', 'Invalid "github://default" notifier DSN: access token is missing.'];
        yield ['github://access_token@default?type=invalid', 'Invalid "github://default" notifier DSN: the "invalid" type is not supported. Supported types for notifier "github" are: "discussion", "issue" (default).'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['invalid://access_token', 'The "invalid" scheme is not supported; supported schemes for notifier "github" are: "github"'];
    }
}
