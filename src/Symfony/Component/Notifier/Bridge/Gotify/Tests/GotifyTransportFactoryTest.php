<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Gotify\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Notifier\Bridge\Gotify\GotifyTransportFactory;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\IncompleteDsnTestTrait;
use Symfony\Component\Notifier\Transport\Dsn;

/**
 * @author searchformyusername <https://github.com/searchformyusername>
 */
final class GotifyTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use IncompleteDsnTestTrait;

    public function createFactory(): GotifyTransportFactory
    {
        return new GotifyTransportFactory();
    }

    public static function createProvider(): iterable
    {
        yield [
            'gotify://host.test',
            'gotify://token@host.test',
        ];

        yield [
            'gotify://host.test:8080',
            'gotify://token@host.test:8080?ssl=false',
        ];

        yield [
            'gotify://host.test/gotify',
            'gotify://token@host.test/gotify',
        ];

        yield [
            'gotify://host.test/gotify',
            'gotify://token@host.test/gotify/',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'gotify://token@host.test'];
        yield [false, 'somethingElse://token@host.test'];
    }

    public static function incompleteDsnProvider(): iterable
    {
        yield 'missing token' => ['gotify://host.test'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://token@host.test'];
    }

    #[DataProvider('endpointProvider')]
    public function testCreatedTransportSendsTheTokenToTheServerOfTheDsn(string $dsn, string $expectedUrl)
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($expectedUrl): JsonMockResponse {
            $this->assertSame($expectedUrl, $url);
            $this->assertContains('X-Gotify-Key: token', $options['headers']);

            return new JsonMockResponse(['id' => 25]);
        });

        $transport = new GotifyTransportFactory(null, $client)->create(new Dsn($dsn));

        $this->assertSame('25', $transport->send(new PushMessage('Hello!', 'World'))->getMessageId());
    }

    public static function endpointProvider(): iterable
    {
        yield 'HTTPS by default' => ['gotify://token@host.test', 'https://host.test/message'];
        yield 'port and plain HTTP' => ['gotify://token@host.test:8080?ssl=false', 'http://host.test:8080/message'];
        yield 'sub-path' => ['gotify://token@host.test/gotify', 'https://host.test/gotify/message'];
    }
}
