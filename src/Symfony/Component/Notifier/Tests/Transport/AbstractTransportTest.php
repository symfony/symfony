<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests\Transport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\Notifier\Event\FailedMessageEvent;
use Symfony\Component\Notifier\Event\MessageEvent;
use Symfony\Component\Notifier\Event\SentMessageEvent;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Message\MessageInterface;
use Symfony\Component\Notifier\Message\SentMessage;
use Symfony\Component\Notifier\Message\SmsMessage;
use Symfony\Component\Notifier\Transport\AbstractTransport;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class AbstractTransportTest extends TestCase
{
    private array $events = [];

    #[DataProvider('provideMessages')]
    public function testSendDispatchesTheReturnedMessage(MessageInterface $message)
    {
        $transport = $this->createTransport();

        $sent = $transport->send($message);

        $this->assertMessageEvent($message);
        $this->assertInstanceOf(SentMessageEvent::class, $this->events[1]);
        $this->assertSame($sent, $this->events[1]->getMessage());
        $this->assertSame($message, $sent->getOriginalMessage());
    }

    public static function provideMessages(): iterable
    {
        yield [new ChatMessage('subject')];
        yield [new SmsMessage('+3312345678', 'subject')];
    }

    #[DataProvider('provideFailures')]
    public function testSendDispatchesAndRethrowsTheOriginalError(MessageInterface $message, \Throwable $error)
    {
        $transport = $this->createTransport();
        $transport->error = $error;
        $caught = null;

        try {
            $transport->send($message);
        } catch (\Throwable $caught) {
        }

        $this->assertSame($error, $caught);
        $this->assertMessageEvent($message);
        $this->assertInstanceOf(FailedMessageEvent::class, $this->events[1]);
        $this->assertSame($message, $this->events[1]->getMessage());
        $this->assertSame($error, $this->events[1]->getError());
    }

    public static function provideFailures(): iterable
    {
        yield [new ChatMessage('subject'), new \RuntimeException()];
        yield [new SmsMessage('+3312345678', 'subject'), new \Exception()];
        yield [new DummyMessage(), new \Error()];
    }

    public function testSchemeIsHttpsByDefault()
    {
        $transport = new DummySchemeTransport(new MockHttpClient());

        $this->assertSame('https', $transport->exposedScheme());
    }

    public function testSetSslSwitchesTheScheme()
    {
        $transport = new DummySchemeTransport(new MockHttpClient());

        $this->assertSame('http', $transport->setSsl(false)->exposedScheme());
        $this->assertSame('https', $transport->setSsl(true)->exposedScheme());
    }

    public function testSetSslNullRestoresTheTransportDefault()
    {
        $transport = (new DummySchemeTransport(new MockHttpClient()))->setSsl(false);

        $this->assertSame('https', $transport->setSsl(null)->exposedScheme());
    }

    public function testTransportCanDefaultToHttp()
    {
        $transport = new DummyPlainHttpTransport(new MockHttpClient());

        $this->assertSame('http', $transport->exposedScheme());
        $this->assertSame('https', $transport->setSsl(true)->exposedScheme());
        $this->assertSame('http', $transport->setSsl(null)->exposedScheme());
    }

    private function createTransport(): DummySchemeTransport
    {
        $dispatcher = $this->createStub(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (object $event) {
            $this->events[] = $event;

            return $event;
        });

        return new DummySchemeTransport(new MockHttpClient(), $dispatcher);
    }

    private function assertMessageEvent(MessageInterface $message): void
    {
        $this->assertCount(2, $this->events);
        $this->assertInstanceOf(MessageEvent::class, $this->events[0]);
        $this->assertSame($message, $this->events[0]->getMessage());
        $this->assertFalse($this->events[0]->isQueued());
    }
}

class DummySchemeTransport extends AbstractTransport
{
    public ?\Throwable $error = null;

    public function __toString(): string
    {
        return \sprintf('dummy://%s', $this->getEndpoint());
    }

    public function supports(MessageInterface $message): bool
    {
        return true;
    }

    public function exposedScheme(): string
    {
        return $this->getHttpScheme();
    }

    protected function doSend(MessageInterface $message): SentMessage
    {
        if ($this->error) {
            throw $this->error;
        }

        return new SentMessage($message, (string) $this);
    }
}

class DummyPlainHttpTransport extends DummySchemeTransport
{
    protected const SSL = false;
}
