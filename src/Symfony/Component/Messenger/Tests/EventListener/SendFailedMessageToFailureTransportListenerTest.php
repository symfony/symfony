<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\EventListener;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageSkipEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

class SendFailedMessageToFailureTransportListenerTest extends TestCase
{
    public function testItSendsToTheFailureTransportWithSenderLocator()
    {
        $receiverName = 'my_receiver';
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')->with($this->callback(function ($envelope) use ($receiverName) {
            $this->assertInstanceOf(Envelope::class, $envelope);
            $sentToFailureTransportStamp = $envelope->last(SentToFailureTransportStamp::class);
            $this->assertNotNull($sentToFailureTransportStamp);
            $this->assertSame($receiverName, $sentToFailureTransportStamp->getOriginalReceiverName());

            return true;
        }))->willReturnArgument(0);

        $serviceLocator = new ServiceLocator([
            $receiverName => static fn () => $sender,
        ]);
        $listener = new SendFailedMessageToFailureTransportListener($serviceLocator);

        $exception = new \Exception('no!');
        $envelope = new Envelope(new \stdClass());
        $event = new WorkerMessageFailedEvent($envelope, 'my_receiver', $exception);

        $listener->onMessageFailed($event);
    }

    public function testDoNothingOnRetryWithServiceLocator()
    {
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->never())->method('send');

        $listener = new SendFailedMessageToFailureTransportListener(new ServiceLocator(['my_receiver' => static fn () => $sender]));

        $envelope = new Envelope(new \stdClass());
        $event = new WorkerMessageFailedEvent($envelope, 'my_receiver', new \Exception());
        $event->setForRetry();

        $listener->onMessageFailed($event);
    }

    public function testDoNotRedeliverToSelfReferentialFailureTransport()
    {
        $receiverName = 'my_receiver';

        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->never())->method('send');

        $serviceLocator = new ServiceLocator([
            $receiverName => static fn () => $sender,
        ]);
        // The failure transport for 'my_receiver' is itself: skip to prevent an infinite loop
        $listener = new SendFailedMessageToFailureTransportListener($serviceLocator, null, [$receiverName => $receiverName]);
        $envelope = new Envelope(new \stdClass());
        $event = new WorkerMessageFailedEvent($envelope, $receiverName, new \Exception());

        $listener->onMessageFailed($event);
    }

    public function testItForwardsToChainedFailureTransportWhenDifferentFromReceiver()
    {
        $receiverName = 'failed';
        $chainedFailureTransportName = 'super_failed';

        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')->with($this->callback(function ($envelope) use ($receiverName) {
            $this->assertInstanceOf(Envelope::class, $envelope);
            $sentToFailureTransportStamp = $envelope->last(SentToFailureTransportStamp::class);
            $this->assertNotNull($sentToFailureTransportStamp);
            $this->assertSame($receiverName, $sentToFailureTransportStamp->getOriginalReceiverName());

            return true;
        }))->willReturnArgument(0);

        $serviceLocator = new ServiceLocator([
            $receiverName => static fn () => $sender,
        ]);
        // The failure transport for 'failed' is 'super_failed' (different): it should forward
        $listener = new SendFailedMessageToFailureTransportListener($serviceLocator, null, [$receiverName => $chainedFailureTransportName]);
        $envelope = new Envelope(new \stdClass());
        $event = new WorkerMessageFailedEvent($envelope, $receiverName, new \Exception());

        $listener->onMessageFailed($event);
    }

    public function testDoNotRedeliverToFailedWithStampFallback()
    {
        $receiverName = 'my_receiver';

        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->never())->method('send');

        // No $failureTransportsByName: falls back to SentToFailureTransportStamp check
        $serviceLocator = new ServiceLocator([
            $receiverName => static fn () => $sender,
        ]);
        $listener = new SendFailedMessageToFailureTransportListener($serviceLocator);
        $envelope = new Envelope(new \stdClass(), [
            new SentToFailureTransportStamp($receiverName),
        ]);
        $event = new WorkerMessageFailedEvent($envelope, $receiverName, new \Exception());

        $listener->onMessageFailed($event);
    }

    public function testDoNotRedeliverToFailedWithStampWhenFailureTransportsAreConfigured()
    {
        $receiverName = 'my_receiver';

        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->never())->method('send');

        // Subscribers may add SentToFailureTransportStamp manually to opt out of the failure transport,
        // even when $failureTransportsByName is populated (e.g. several transports share one listener).
        $serviceLocator = new ServiceLocator([
            $receiverName => static fn () => $sender,
        ]);
        $listener = new SendFailedMessageToFailureTransportListener($serviceLocator, null, [$receiverName => 'failed']);
        $envelope = new Envelope(new \stdClass(), [
            new SentToFailureTransportStamp($receiverName),
        ]);
        $event = new WorkerMessageFailedEvent($envelope, $receiverName, new \Exception());

        $listener->onMessageFailed($event);
    }

    public function testDoNothingIfFailureTransportIsNotDefined()
    {
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->never())->method('send');

        $listener = new SendFailedMessageToFailureTransportListener(new ServiceLocator([]), null);

        $exception = new \Exception('no!');
        $envelope = new Envelope(new \stdClass());
        $event = new WorkerMessageFailedEvent($envelope, 'my_receiver', $exception);

        $listener->onMessageFailed($event);
    }

    public function testItSendsToTheFailureTransportWithMultipleFailedTransports()
    {
        $receiverName = 'my_receiver';
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')->with($this->callback(function ($envelope) use ($receiverName) {
            $this->assertInstanceOf(Envelope::class, $envelope);
            $sentToFailureTransportStamp = $envelope->last(SentToFailureTransportStamp::class);
            $this->assertNotNull($sentToFailureTransportStamp);
            $this->assertSame($receiverName, $sentToFailureTransportStamp->getOriginalReceiverName());

            return true;
        }))->willReturnArgument(0);

        $otherSender = $this->createMock(SenderInterface::class);
        $otherSender->expects($this->never())->method('send');
        $serviceLocator = new ServiceLocator([
            'other_receiver' => static fn () => $otherSender,
            $receiverName => static fn () => $sender,
        ]);

        $listener = new SendFailedMessageToFailureTransportListener($serviceLocator);

        $exception = new \Exception('no!');
        $envelope = new Envelope(new \stdClass());
        $event = new WorkerMessageFailedEvent($envelope, 'my_receiver', $exception);

        $listener->onMessageFailed($event);
    }

    public function testSkippedMessageWithoutOriginalTransportGoesBackToTheFailureTransportItWasReceivedFrom()
    {
        $sender = $this->createMock(SenderInterface::class);
        $sender->expects($this->once())->method('send')
            ->with($this->callback(static fn (Envelope $envelope) => null === $envelope->last(SentToFailureTransportStamp::class)))
            ->willReturnArgument(0);
        $chainedSender = $this->createMock(SenderInterface::class);
        $chainedSender->expects($this->never())->method('send');

        $serviceLocator = new ServiceLocator([
            'my_receiver' => static fn () => $sender,
            'failed' => static fn () => $chainedSender,
        ]);
        $listener = new SendFailedMessageToFailureTransportListener($serviceLocator, null, ['my_receiver' => 'failed', 'failed' => 'super_failed']);

        $listener->onMessageSkip(new WorkerMessageSkipEvent(new Envelope(new \stdClass()), 'failed'));
    }
}
