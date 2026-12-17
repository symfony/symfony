<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Ntfy\Tests;

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Notifier\Bridge\Ntfy\NtfyTransportFactory;
use Symfony\Component\Notifier\Event\SentMessageEvent;
use Symfony\Component\Notifier\Message\PushMessage;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Component\Notifier\Transport\TransportFactoryInterface;

/**
 * @author Mickael Perraud <mikaelkael.fr@gmail.com>
 */
final class NtfyTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    public function createFactory(): TransportFactoryInterface
    {
        return new NtfyTransportFactory();
    }

    public function testSecureHttpOption()
    {
        $cases = [
            '' => true,
            'secureHttp=1' => true,
            'secureHttp=on' => true,
            'secureHttp=0' => false,
            'secureHttp=' => false,
            'secureHttp=off' => false,
            'secureHttp=Off' => false,
            'secureHttp=FALSE' => false,
        ];

        foreach ($cases as $query => $secureHttp) {
            $transport = $this->createFactory()->create(new Dsn('ntfy://user:password@default/test?'.$query));
            $this->assertSame($secureHttp, (new \ReflectionProperty(AbstractTransport::class, 'ssl'))->getValue($transport), $query);
        }
    }

    public function testCreateUsesGivenHttpClientAndDispatcher()
    {
        $client = new MockHttpClient(new MockResponse(json_encode(['id' => '2BYIwRmvBKcv'])));
        $dispatcher = new EventDispatcher();
        $sentMessages = [];
        $dispatcher->addListener(SentMessageEvent::class, static function (SentMessageEvent $event) use (&$sentMessages): void {
            $sentMessages[] = $event->getMessage();
        });

        $transport = (new NtfyTransportFactory($dispatcher, $client))->create(new Dsn('ntfy://host.test/test'));
        $sentMessage = $transport->send(new PushMessage('Hello', 'World'));

        $this->assertSame(1, $client->getRequestsCount());
        $this->assertSame('2BYIwRmvBKcv', $sentMessage->getMessageId());
        $this->assertSame([$sentMessage], $sentMessages);
    }

    public static function createProvider(): iterable
    {
        yield [
            'ntfy://ntfy.sh/test',
            'ntfy://user:password@default/test',
        ];
        yield [
            'ntfy://ntfy.sh/test',
            'ntfy://:password@default/test',
        ];
        yield [
            'ntfy://ntfy.sh:8888/test',
            'ntfy://user:password@default:8888/test?secureHttp=off',
        ];
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'ntfy://default/test'];
        yield [false, 'somethingElse://default/test'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://default/test'];
    }
}
