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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mime\Part\File;
use Symfony\Component\Notifier\Bridge\Jira\JiraOptions;
use Symfony\Component\Notifier\Bridge\Jira\JiraTransportFactory;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;
use Symfony\Component\Notifier\Test\MissingRequiredOptionTestTrait;
use Symfony\Component\Notifier\Transport\Dsn;

/**
 * @author https://github.com/kevinonthebit
 */
final class JiraTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;
    use MissingRequiredOptionTestTrait;

    public function createFactory(): JiraTransportFactory
    {
        return new JiraTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield 'Default.' => [
            'jira://api.atlassian.com',
            'jira://email:token@default?cloud_id=cloud_id',
        ];

        yield 'Token without email.' => [
            'jira://api.atlassian.com',
            'jira://:token@default?cloud_id=cloud_id',
        ];

        yield 'Provided host and port.' => [
            'jira://example.com:8080',
            'jira://email:token@example.com:8080?cloud_id=cloud_id',
        ];

        yield 'Provided project ID and key.' => [
            'jira://api.atlassian.com?project_id=10000&project_key=KAN',
            'jira://email:token@default?cloud_id=cloud_id&project_id=10000&project_key=KAN',
        ];

        yield 'Provided issue type ID and name.' => [
            'jira://api.atlassian.com?issue_type_id=20000&issue_type_name=Task',
            'jira://email:token@default?cloud_id=cloud_id&issue_type_id=20000&issue_type_name=Task',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'jira://email:token@default?cloud_id=cloud_id'];
        yield [false, 'invalid://email:token@default?cloud_id=cloud_id'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield ['jira://email@default?cloud_id=cloud_id', 'Invalid "jira://default" notifier DSN: Password is not set.'];
        yield ['jira://email:@default?cloud_id=cloud_id', 'Invalid "jira://default" notifier DSN: Password is not set.'];
    }

    public static function missingRequiredOptionProvider(): iterable
    {
        yield ['jira://email:token@default', 'The option "cloud_id" is required but missing.'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['invalid://email:token@default?cloud_id=cloud_id', 'The "invalid" scheme is not supported; supported schemes for notifier "jira" are: "jira"'];
    }

    #[DataProvider('authorizationProvider')]
    public function testCreatedTransportAuthenticates(string $dsn, string $expectedAuthorization)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedAuthorization): MockResponse {
            $this->assertSame('https://api.atlassian.com/ex/jira/cloud_id/rest/api/3/issue', $url);
            $this->assertSame($expectedAuthorization, $options['normalized_headers']['authorization'][0]);

            return new MockResponse('{"id":"30000"}', ['http_code' => 201]);
        });

        $transport = new JiraTransportFactory(null, $client)->create(new Dsn($dsn));

        $this->assertSame('30000', $transport->send(new ChatMessage('Foo'))->getMessageId());
    }

    public static function authorizationProvider(): iterable
    {
        yield 'Basic auth with an email.' => [
            'jira://me@example.com:token@default?cloud_id=cloud_id&project_id=10000&issue_type_id=20000',
            'Authorization: Basic '.base64_encode('me@example.com:token'),
        ];

        yield 'Bearer token without email.' => [
            'jira://:token@default?cloud_id=cloud_id&project_id=10000&issue_type_id=20000',
            'Authorization: Bearer token',
        ];
    }

    public function testCreatedTransportLogsAttachmentErrors()
    {
        $client = new MockHttpClient([
            new MockResponse('{"id":"30000"}', ['http_code' => 201]),
            new MockResponse('', ['http_code' => 500]),
        ]);
        $logger = new TestLogger();

        $transport = new JiraTransportFactory(null, $client, $logger)->create(new Dsn('jira://email:token@default?cloud_id=cloud_id&project_id=10000&issue_type_id=20000'));
        $transport->send(new ChatMessage('Foo', new JiraOptions()->attachment([new File(__DIR__.'/attachment.txt')])));

        $this->assertSame([['error', 'Unable to add attachment to the created Jira issue (status code: 500).']], $logger->logs);
    }
}
