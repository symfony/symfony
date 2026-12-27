<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Logger\Tests;

use Psr\Log\NullLogger;
use Symfony\Component\Notifier\Bridge\Logger\LoggerTransportFactory;
use Symfony\Component\Notifier\Event\MessageEvent;
use Symfony\Component\Notifier\Event\SentMessageEvent;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class LoggerTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    public function createFactory(): LoggerTransportFactory
    {
        return new LoggerTransportFactory(new NullLogger());
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'logger://default'];
        yield [false, 'somethingElse://default'];
    }

    public static function createProvider(): iterable
    {
        yield ['logger://default', 'logger://default'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://default'];
    }

    public function testMissingRequiredLoggerDependency()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot create a transport for scheme "logger" without providing an implementation of "Psr\Log\LoggerInterface".');

        (new LoggerTransportFactory())->create(new Dsn('logger://default'));
    }

    public function testTheTransportDispatchesEvents()
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->exactly(2))->method('dispatch')->with($this->logicalOr($this->isInstanceOf(MessageEvent::class), $this->isInstanceOf(SentMessageEvent::class)))->willReturnArgument(0);

        (new LoggerTransportFactory(new NullLogger(), $dispatcher))->create(new Dsn('logger://default'))->send(new ChatMessage('Hello!'));
    }
}
