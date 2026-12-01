<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Scheduler\Exception\InvalidArgumentException;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\RecurringMessage;

class RecurringMessageTest extends TestCase
{
    public function testCanCreateHashedCronMessage()
    {
        $object = new DummyStringableMessage();

        $this->assertSame('30 0 * * *', (string) RecurringMessage::cron('#midnight', $object)->getTrigger());
        $this->assertSame('30 0 * * 3', (string) RecurringMessage::cron('#weekly', $object)->getTrigger());
    }

    public function testHashedCronContextIsRequiredIfMessageIsNotStringable()
    {
        $this->expectException(InvalidArgumentException::class);

        RecurringMessage::cron('#midnight', new \stdClass());
    }

    public function testNthWeekdayCronDoesNotRequireAStringableMessage()
    {
        $this->assertSame('0 9 * * 1#2', (string) RecurringMessage::cron('0 9 * * 1#2', new \stdClass())->getTrigger());
    }

    public function testHashedCronExpressionIsBuiltFromTheMessageInsideTheEnvelope()
    {
        $message = new DummyStringableMessage();

        $this->assertSame(
            (string) RecurringMessage::cron('#midnight', $message)->getTrigger(),
            (string) RecurringMessage::cron('#midnight', new Envelope($message))->getTrigger(),
        );
    }

    public function testTaskIsDescribedByTheMessageInsideTheEnvelope()
    {
        $message = RecurringMessage::cron('* * * * *', new Envelope(new DummyStringableMessage()));

        $this->assertSame(DummyStringableMessage::class.' (my task)', (string) $message->getProvider());
    }

    public function testEnvelopeIsTheMessageThatGetsDispatched()
    {
        $envelope = new Envelope(new DummyStringableMessage());
        $message = RecurringMessage::cron('* * * * *', $envelope);
        $context = new MessageContext('dummy', $message->getId(), $message->getTrigger(), new \DateTimeImmutable());

        $this->assertSame([$envelope], [...$message->getMessages($context)]);
    }

    public function testPeriodicMessageIdUsesConfiguredBounds()
    {
        $message = new \stdClass();
        $this->assertSame('9f927b4f', RecurringMessage::every(86400, $message)->getId());
        $this->assertSame(RecurringMessage::every(86400, $message, 'now')->getId(), RecurringMessage::every(86400, $message, 'now')->getId());

        $from = new \DateTimeImmutable('2024-08-01 12:00:00.123456 Europe/London');
        $id = RecurringMessage::every('1 day', $message, $from)->getId();
        $this->assertNotSame($id, RecurringMessage::every('1 day', $message, $from->modify('+1 microsecond'))->getId());
        $this->assertNotSame($id, RecurringMessage::every('1 day', $message, $from->setTimezone(new \DateTimeZone('Africa/Lagos')))->getId());
    }

    public function testPeriodicMessageIdDoesNotDependOnTheDefaultTimezone()
    {
        $timezone = date_default_timezone_get();

        try {
            date_default_timezone_set('UTC');
            $id = RecurringMessage::every('1 day', new \stdClass(), '09:00 UTC')->getId();

            date_default_timezone_set('Europe/Paris');
            $this->assertSame($id, RecurringMessage::every('1 day', new \stdClass(), '09:00 UTC')->getId());
        } finally {
            date_default_timezone_set($timezone);
        }
    }

    public function testUniqueId()
    {
        $message1 = RecurringMessage::cron('* * * * *', new \stdClass());
        $message2 = RecurringMessage::cron('* 5 * * *', new \stdClass());

        $this->assertSame($message1->getId(), (clone $message1)->getId());
        $this->assertNotSame($message1->getId(), $message2->getId());
    }

    public function testCronMessageIdDependsOnTheTimezone()
    {
        $message = new \stdClass();
        $paris = RecurringMessage::cron('0 9 * * *', $message, 'Europe/Paris');
        $tokyo = RecurringMessage::cron('0 9 * * *', $message, 'Asia/Tokyo');

        $this->assertSame('e78bf012', RecurringMessage::cron('0 9 * * *', $message)->getId());
        $this->assertSame('0 9 * * *', (string) $paris->getTrigger());
        $this->assertNotSame($paris->getId(), $tokyo->getId());
        $this->assertNotSame($paris->withJitter()->getId(), $tokyo->withJitter()->getId());
        $this->assertSame($paris->getId(), RecurringMessage::cron('0 9 * * *', $message, new \DateTimeZone('Europe/Paris'))->getId());
    }
}

class DummyStringableMessage implements \Stringable
{
    public function __toString(): string
    {
        return 'my task';
    }
}
