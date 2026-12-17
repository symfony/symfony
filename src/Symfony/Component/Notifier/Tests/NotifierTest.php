<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Channel\ChannelInterface;
use Symfony\Component\Notifier\Channel\ChannelPolicy;
use Symfony\Component\Notifier\Channel\SmsChannel;
use Symfony\Component\Notifier\Exception\LogicException;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\Notifier;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\Recipient\RecipientInterface;
use Symfony\Component\Notifier\Transport\NullTransport;

/**
 * @author Smaïne Milianni <smaine.milianni@gmail.com>
 */
final class NotifierTest extends TestCase
{
    public function testItThrowAnExplicitErrorIfAnSmsChannelDoesNotHaveRecipient()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The "sms" channel needs a Recipient.');

        $notifier = new Notifier(['sms' => new SmsChannel(new NullTransport())]);
        $notifier->send(new Notification('Hello World!', ['sms/twilio']));
    }

    public function testSendNotifiesEachChannelRightAfterCheckingIt()
    {
        $log = new \ArrayObject();
        $notifier = new Notifier(['chat' => $this->createChannel('chat', $log), 'email' => $this->createChannel('email', $log)]);
        $alice = new Recipient('alice@example.com');
        $bob = new Recipient('bob@example.com');

        $notifier->send(new Notification('Hello', ['chat/slack', 'email']), $alice, $bob);

        $this->assertSame([
            ['supports', 'chat', $alice],
            ['notify', 'chat', $alice, 'slack'],
            ['supports', 'email', $alice],
            ['notify', 'email', $alice, null],
            ['supports', 'chat', $bob],
            ['notify', 'chat', $bob, 'slack'],
            ['supports', 'email', $bob],
            ['notify', 'email', $bob, null],
        ], $log->getArrayCopy());
    }

    public function testSendStopsAtTheFirstUnsupportedChannel()
    {
        $log = new \ArrayObject();
        $notifier = new Notifier(['chat' => $this->createChannel('chat', $log), 'push' => $this->createChannel('push', $log, false), 'email' => $this->createChannel('email', $log)]);
        $alice = new Recipient('alice@example.com');

        try {
            $notifier->send(new Notification('Hello', ['chat', 'push', 'email']), $alice);
            $this->fail('A LogicException should have been thrown.');
        } catch (LogicException $e) {
            $this->assertSame('The "push" channel is not supported.', $e->getMessage());
        }

        $this->assertSame([
            ['supports', 'chat', $alice],
            ['notify', 'chat', $alice, null],
            ['supports', 'push', $alice],
        ], $log->getArrayCopy());
    }

    public function testSendUsesThePolicyOnlyWhenTheNotificationHasNoChannels()
    {
        $log = new \ArrayObject();
        $notifier = new Notifier(['chat' => $this->createChannel('chat', $log), 'email' => $this->createChannel('email', $log)], new ChannelPolicy(['urgent' => ['email']]));
        $alice = new Recipient('alice@example.com');

        $notifier->send(new Notification('Hello', ['chat']), $alice);
        $notifier->send((new Notification('Hello'))->importance(Notification::IMPORTANCE_URGENT), $alice);

        $this->assertSame([
            ['supports', 'chat', $alice],
            ['notify', 'chat', $alice, null],
            ['supports', 'email', $alice],
            ['notify', 'email', $alice, null],
        ], $log->getArrayCopy());
    }

    public function testSendWithoutChannelsAndWithoutPolicy()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('Unable to determine which channels to use to send the "%s" notification; you should either pass channels in the constructor, override its "getChannels()" method, or configure a "%s".', Notification::class, ChannelPolicy::class));

        (new Notifier([]))->send(new Notification('Hello'));
    }

    public function testSendWhenThePolicyReturnsNoChannels()
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(\sprintf('Unable to determine which channels to use to send the "%s" notification; the "%s" returns no channels for importance "low"; you should either pass channels in the constructor, override its "getChannels()" method.', Notification::class, ChannelPolicy::class));

        (new Notifier([], new ChannelPolicy(['low' => []])))->send((new Notification('Hello'))->importance(Notification::IMPORTANCE_LOW));
    }

    private function createChannel(string $name, \ArrayObject $log, bool $supports = true): ChannelInterface
    {
        return new class($name, $log, $supports) implements ChannelInterface {
            public function __construct(
                private string $name,
                private \ArrayObject $log,
                private readonly bool $supports,
            ) {
            }

            public function notify(Notification $notification, RecipientInterface $recipient, ?string $transportName = null): void
            {
                $this->log[] = ['notify', $this->name, $recipient, $transportName];
            }

            public function supports(Notification $notification, RecipientInterface $recipient): bool
            {
                $this->log[] = ['supports', $this->name, $recipient];

                return $this->supports;
            }
        };
    }
}
