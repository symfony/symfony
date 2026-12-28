<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailway\Tests\RemoteEvent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Bridge\Mailway\RemoteEvent\MailwayPayloadConverter;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\RemoteEvent;

class MailwayPayloadConverterTest extends TestCase
{
    #[DataProvider('getEventsWithoutMailerEvent')]
    public function testOtherEventsAreRemoteEventsNamedAfterTheirType(array $payload, string $id)
    {
        $this->assertEquals(new RemoteEvent($payload['type'], $id, $payload), (new MailwayPayloadConverter())->convert($payload));
    }

    public static function getEventsWithoutMailerEvent(): iterable
    {
        yield 'about an email' => [['id' => 'we.1', 'type' => 'mail.archived', 'data' => ['mail' => ['uid' => 'm.1']]], 'm.1'];
        yield 'about something else' => [['id' => 'we.1', 'type' => 'domain.verified', 'data' => []], 'we.1'];
        yield 'about an email of another shape' => [['id' => 'we.1', 'type' => 'mail.archived', 'data' => ['mail' => ['uid' => ['m.1']]]], 'we.1'];
    }

    public function testEachRecipientGetsItsOwnEvent()
    {
        $payload = $this->createPayload('mail.bounced', [
            'bounce' => 'permanent',
            'recipients' => ['a@example.org', 'b@example.org', 'c@example.org'],
            'diagnostic' => ['bounce_subtype' => 'General', 'recipients' => [['email' => 'b@example.org', 'diagnostic_code' => '550 b'], ['email' => 'a@example.org', 'diagnostic_code' => '550 a']]],
        ]);

        $events = (new MailwayPayloadConverter())->convertRecipients($payload);

        $this->assertSame(['a@example.org', 'b@example.org', 'c@example.org'], array_map(static fn (MailerDeliveryEvent $event) => $event->getRecipientEmail(), $events));
        $this->assertSame(['550 a', '550 b', 'General'], array_map(static fn (MailerDeliveryEvent $event) => $event->getReason(), $events));
        $this->assertEquals($events[0], (new MailwayPayloadConverter())->convert($payload));
    }

    public function testEmailWithoutARecipientInToStillGetsAnEvent()
    {
        $event = (new MailwayPayloadConverter())->convert($this->createPayload('mail.accepted', ['mail' => ['uid' => 'm.1', 'to' => []]]));

        $this->assertSame(MailerDeliveryEvent::RECEIVED, $event->getName());
        $this->assertSame('', $event->getRecipientEmail());
    }

    #[DataProvider('getFailures')]
    public function testOnlyAPermanentRefusalOfTheRecipientIsABounce(string $reason, string $name)
    {
        $event = (new MailwayPayloadConverter())->convert($this->createPayload('mail.failed', ['reason' => $reason]));

        $this->assertSame($name, $event->getName());
        $this->assertSame($reason, $event->getReason());
    }

    public static function getFailures(): iterable
    {
        yield ['provider_refused', MailerDeliveryEvent::BOUNCE];
        yield ['rule', MailerDeliveryEvent::DROPPED];
    }

    #[DataProvider('getReasons')]
    public function testReason(string $type, array $data, string $reason)
    {
        $event = (new MailwayPayloadConverter())->convert($this->createPayload($type, $data));

        $this->assertSame($reason, $event->getReason());
    }

    public static function getReasons(): iterable
    {
        yield 'bounce without the reply of the server' => ['mail.bounced', ['bounce' => 'permanent', 'diagnostic' => ['bounce_subtype' => 'General', 'recipients' => [['diagnostic_code' => null]]]], 'General'];
        yield 'bounce without details' => ['mail.bounced', ['bounce' => 'permanent', 'diagnostic' => null], ''];
        yield 'delay without the reply of the server' => ['mail.delayed', ['diagnostic' => ['delay_type' => 'MailboxFull']], 'MailboxFull'];
        yield 'delay before a provider accepted the email' => ['mail.delayed', ['diagnostic' => ['kind' => 'delay', 'error_type' => 'rate_limit']], 'rate_limit'];
        yield 'failure of the last attempt' => ['mail.failed', ['reason' => 'exhausted', 'error_type' => 'auth', 'error' => 'The provider refused the credentials.'], 'The provider refused the credentials.'];
    }

    public function testEmailWithoutMetadata()
    {
        $event = (new MailwayPayloadConverter())->convert($this->createPayload('mail.delivered', ['recipients' => ['customer@example.org'], 'mail' => ['uid' => 'm.1', 'to' => [], 'tags' => [], 'metadata' => null]]));

        $this->assertSame([], $event->getMetadata());
        $this->assertSame('customer@example.org', $event->getRecipientEmail());
    }

    #[DataProvider('getMalformedPayloads')]
    public function testMalformedPayloadIsRefused(array $payload, string $message)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage($message);

        (new MailwayPayloadConverter())->convert($payload);
    }

    public static function getMalformedPayloads(): iterable
    {
        yield 'empty' => [[], 'Payload is malformed.'];
        yield 'no data' => [['id' => 'we.1', 'type' => 'mail.delivered'], 'Payload is malformed.'];
        yield 'no mail' => [['id' => 'we.1', 'type' => 'mail.delivered', 'data' => ['occurred_at' => '2026-11-01T21:05:14.000Z']], 'The payload of the "mail.delivered" event is malformed.'];
        yield 'no time' => [['id' => 'we.1', 'type' => 'mail.delivered', 'data' => ['mail' => ['uid' => 'm.1']]], 'The payload of the "mail.delivered" event is malformed.'];
        yield 'no id' => [['type' => 'webhook.test', 'data' => []], 'Payload is malformed.'];
        yield 'recipient is not a string' => [['id' => 'we.1', 'type' => 'mail.delivered', 'data' => ['mail' => ['uid' => 'm.1'], 'occurred_at' => '2026-11-01T21:05:14.000Z', 'recipients' => [['email' => 'a@example.org']]]], 'The payload of the "mail.delivered" event is malformed.'];
        yield 'tags are not a list' => [['id' => 'we.1', 'type' => 'mail.delivered', 'data' => ['mail' => ['uid' => 'm.1', 'tags' => 'invoice'], 'occurred_at' => '2026-11-01T21:05:14.000Z']], 'The payload of the "mail.delivered" event is malformed.'];
        yield 'invalid time' => [['id' => 'we.1', 'type' => 'mail.delivered', 'data' => ['mail' => ['uid' => 'm.1'], 'occurred_at' => 'yesterday']], 'Invalid date "yesterday".'];
    }

    private function createPayload(string $type, array $data): array
    {
        return ['id' => 'we.1', 'type' => $type, 'data' => $data + ['occurred_at' => '2026-11-01T21:05:14.000Z', 'mail' => ['uid' => 'm.1', 'to' => ['customer@example.org']]]];
    }
}
