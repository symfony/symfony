<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Jira\Tests;

use Symfony\Component\Notifier\Bridge\Jira\JiraTransportFactory;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;

/**
 * @author https://github.com/kevinonthebit
 */
final class JiraTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function createFactory(): JiraTransportFactory
    {
        return new JiraTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield 'Default.' => [
            'jira://api.atlassian.com?api_version=3',
            'jira://cloud_id:token@default?api_version=3',
        ];

        yield 'Provided host and port.' => [
            'jira://example.com:8080?api_version=3',
            'jira://cloud_id:token@example.com:8080?api_version=3',
        ];

        yield 'Provided project ID and key.' => [
            'jira://api.atlassian.com?api_version=3&project_id=10000&project_key=KAN',
            'jira://cloud_id:token@default?api_version=3&project_id=10000&project_key=KAN',
        ];

        yield 'Provided issue type ID and name.' => [
            'jira://api.atlassian.com?api_version=3&issue_type_id=20000&issue_type_name=Task',
            'jira://cloud_id:token@default?api_version=3&issue_type_id=20000&issue_type_name=Task',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'jira://cloud_id:token@default'];
        yield [false, 'invalid://cloud_id:token@default'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['jira://cloud_id:token@default', 'The option "api_version" is required but missing.'];
        yield ['jira://:token@default?api_version=3', 'Invalid "jira://default" notifier DSN: User is not set.'];
        yield ['jira://cloud_id:@default?api_version=3', 'Invalid "jira://default" notifier DSN: Password is not set.'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['invalid://cloud_id:token@default', 'The "invalid" scheme is not supported; supported schemes for notifier "jira" are: "jira"'];
    }
}
