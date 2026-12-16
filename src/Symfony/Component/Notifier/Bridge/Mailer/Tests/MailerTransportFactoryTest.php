<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Mailer\Tests;

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Notifier\Bridge\Mailer\MailerTransportFactory;
use Symfony\Component\Notifier\Event\MessageEvent;
use Symfony\Component\Notifier\Event\SentMessageEvent;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Message\ChatMessage;
use Symfony\Component\Notifier\Test\AbstractTransportFactoryTestCase;
use Symfony\Component\Notifier\Test\MissingRequiredOptionTestTrait;
use Symfony\Component\Notifier\Transport\Dsn;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class MailerTransportFactoryTest extends AbstractTransportFactoryTestCase
{
    use MissingRequiredOptionTestTrait;

    public function createFactory(): MailerTransportFactory
    {
        return new MailerTransportFactory(new Mailer(new NullTransport()));
    }

    public static function supportsProvider(): iterable
    {
        yield [true, 'mailer://default?to=recipient@example.com&from=sender@example.com'];
        yield [false, 'somethingElse://default?to=recipient@example.com&from=sender@example.com'];
    }

    public static function createProvider(): iterable
    {
        yield ['mailer://default?to=recipient@example.com&from=sender@example.com', 'mailer://default?to=recipient@example.com&from=sender@example.com'];
        yield ['mailer://mailchimp?to=recipient@example.com&from=sender@example.com', 'mailer://mailchimp?to=recipient@example.com&from=sender@example.com'];
    }

    public static function unsupportedSchemeProvider(): iterable
    {
        yield ['somethingElse://default?to=recipient@example.com&from=sender@example.com'];
    }

    public static function missingRequiredOptionProvider(): iterable
    {
        yield 'missing option: from' => ['mailer://default?to=recipient@example.com', 'The option "from" is required but missing.'];
        yield 'missing option: to' => ['mailer://default?from=sender@example.com', 'The option "to" is required but missing.'];
    }

    public function testMissingRequiredMailerDependency()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Cannot create a transport for scheme "mailer" without providing an implementation of "Symfony\Component\Mailer\MailerInterface".');

        (new MailerTransportFactory())->create(new Dsn('mailer://default?to=recipient@example.com&from=sender@example.com'));
    }

    public function testTheTransportDispatchesEvents()
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->exactly(2))->method('dispatch')->with($this->logicalOr($this->isInstanceOf(MessageEvent::class), $this->isInstanceOf(SentMessageEvent::class)))->willReturnArgument(0);

        (new MailerTransportFactory(new Mailer(new NullTransport()), $dispatcher))->create(new Dsn('mailer://default?to=recipient@example.com&from=sender@example.com'))->send(new ChatMessage('Hello!'));
    }
}
