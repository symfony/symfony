<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Tests\DataCollector;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\DataCollector\MessageDataCollector;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class MessageDataCollectorTest extends TestCase
{
    public function testCollect()
    {
        $logger = new MessageLoggerListener();
        $collector = new MessageDataCollector($logger);

        $logger->onMessage($this->createMessageEvent('First'));
        $collector->collect(new Request(), new Response());

        $this->assertSame(['First'], $this->getSubjects($collector));
    }

    public function testCollectAfterReset()
    {
        $logger = new MessageLoggerListener();
        $collector = new MessageDataCollector($logger);

        $logger->onMessage($this->createMessageEvent('First'));
        $collector->collect(new Request(), new Response());

        $logger->reset();
        $collector->reset();

        $logger->onMessage($this->createMessageEvent('Second'));
        $collector->collect(new Request(), new Response());

        $this->assertSame(['Second'], $this->getSubjects($collector));
    }

    private function createMessageEvent(string $subject): MessageEvent
    {
        $message = (new Email())->from('fabien@example.com')->to('helene@example.com')->subject($subject)->text('Body');
        $envelope = new Envelope(new Address('fabien@example.com'), [new Address('helene@example.com')]);

        return new MessageEvent($message, $envelope, 'smtp');
    }

    private function getSubjects(MessageDataCollector $collector): array
    {
        return array_map(static fn (Email $message): ?string => $message->getSubject(), $collector->getEvents()->getMessages());
    }
}
