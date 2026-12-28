<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RemoteEvent\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Event\Sms\SmsEvent;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\ClassDiscriminatorFromClassMetadata;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;

class RemoteEventTest extends TestCase
{
    #[DataProvider('provideEvents')]
    public function testTheClassOfTheEventIsKeptByTheSerializer(RemoteEvent $event)
    {
        $serializer = self::createSerializer();
        $message = new ConsumeRemoteEventMessage('mailer', $event);

        $this->assertEquals($message, $serializer->deserialize($serializer->serialize($message, 'json'), ConsumeRemoteEventMessage::class, 'json'));
    }

    public static function provideEvents(): iterable
    {
        yield [new RemoteEvent('invoice.paid', 'id', ['amount' => 100])];

        $event = new MailerDeliveryEvent(MailerDeliveryEvent::BOUNCE, 'id', ['foo' => 'bar']);
        $event->setDate(new \DateTimeImmutable('2026-01-02 03:04:05'));
        $event->setRecipientEmail('jane@example.com');
        $event->setMetadata(['order' => '12']);
        $event->setTags(['welcome']);
        $event->setReason('mailbox full');
        yield [$event];

        $event = new MailerEngagementEvent(MailerEngagementEvent::CLICK, 'id', []);
        $event->setDate(new \DateTimeImmutable('2026-01-02 03:04:05'));
        yield [$event];

        $event = new SmsEvent(SmsEvent::DELIVERED, 'id', []);
        $event->setRecipientPhone('+33600000000');
        yield [$event];
    }

    public function testDeserializeWithoutType()
    {
        $event = self::createSerializer()->deserialize('{"name": "invoice.paid", "id": "id", "payload": {"amount": 100}}', RemoteEvent::class, 'json');

        $this->assertEquals(new RemoteEvent('invoice.paid', 'id', ['amount' => 100]), $event);
    }

    private static function createSerializer(): Serializer
    {
        $metadataFactory = new ClassMetadataFactory(new AttributeLoader());

        return new Serializer([
            new DateTimeNormalizer(),
            new ObjectNormalizer($metadataFactory, null, null, new ReflectionExtractor(), new ClassDiscriminatorFromClassMetadata($metadataFactory)),
        ], [new JsonEncoder()]);
    }
}
