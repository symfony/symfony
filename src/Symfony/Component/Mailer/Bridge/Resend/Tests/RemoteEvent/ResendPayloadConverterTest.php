<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Resend\Tests\RemoteEvent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Bridge\Resend\RemoteEvent\ResendPayloadConverter;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;

class ResendPayloadConverterTest extends TestCase
{
    private const BOUNCE_MESSAGE = "The recipient's email address is on the suppression list because it has a recent history of producing hard bounces.";
    private const SUPPRESSION_MESSAGE = 'Resend has suppressed sending to this address because it is on the account-level suppression list.';

    #[DataProvider('provideDroppedEvents')]
    public function testDroppedEvent(string $type, array $extraData, string $expectedReason)
    {
        $converter = new ResendPayloadConverter();

        $event = $converter->convert([
            'type' => $type,
            'created_at' => '2024-04-08T09:43:09.500Z',
            'data' => [
                'created_at' => '2024-04-08T09:43:09.438Z',
                'email_id' => '172c41ce-ba6d-4281-8a7a-541faa725748',
                'from' => 'test@resend.com',
                'to' => ['test@example.com'],
                'subject' => 'Test subject',
            ] + $extraData,
        ]);

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertSame(MailerDeliveryEvent::DROPPED, $event->getName());
        $this->assertSame('172c41ce-ba6d-4281-8a7a-541faa725748', $event->getId());
        $this->assertSame($expectedReason, $event->getReason());
        $this->assertSame('test@example.com', $event->getRecipientEmail());
    }

    public static function provideDroppedEvents(): iterable
    {
        yield 'email.failed' => [
            'email.failed',
            ['failed' => ['reason' => 'reached_daily_quota']],
            'reached_daily_quota',
        ];

        yield 'email.suppressed' => [
            'email.suppressed',
            ['suppressed' => ['message' => self::SUPPRESSION_MESSAGE, 'type' => 'OnAccountSuppressionList']],
            self::SUPPRESSION_MESSAGE,
        ];
    }

    #[DataProvider('provideBouncedEvents')]
    public function testBouncedEvent(array $extraData, string $expectedReason)
    {
        $converter = new ResendPayloadConverter();

        $event = $converter->convert([
            'type' => 'email.bounced',
            'created_at' => '2024-04-08T09:43:09.500Z',
            'data' => [
                'created_at' => '2024-04-08T09:43:09.438Z',
                'email_id' => '172c41ce-ba6d-4281-8a7a-541faa725748',
                'from' => 'test@resend.com',
                'to' => ['test@example.com'],
                'subject' => 'Test subject',
            ] + $extraData,
        ]);

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertSame(MailerDeliveryEvent::BOUNCE, $event->getName());
        $this->assertSame($expectedReason, $event->getReason());
    }

    public static function provideBouncedEvents(): iterable
    {
        yield 'with bounce details' => [
            ['bounce' => ['message' => self::BOUNCE_MESSAGE, 'subType' => 'Suppressed', 'type' => 'Permanent']],
            self::BOUNCE_MESSAGE,
        ];

        yield 'without bounce details' => [[], ''];
    }

    public function testDeliveryEventWithoutFailureCarriesNoReason()
    {
        $converter = new ResendPayloadConverter();

        $event = $converter->convert([
            'type' => 'email.delivered',
            'created_at' => '2024-04-08T09:43:09.500Z',
            'data' => [
                'created_at' => '2024-04-08T09:43:09.438Z',
                'email_id' => '172c41ce-ba6d-4281-8a7a-541faa725748',
                'from' => 'test@resend.com',
                'to' => ['test@example.com'],
                'subject' => 'Test subject',
            ],
        ]);

        $this->assertInstanceOf(MailerDeliveryEvent::class, $event);
        $this->assertSame(MailerDeliveryEvent::DELIVERED, $event->getName());
        $this->assertSame('', $event->getReason());
    }

    #[DataProvider('provideRfc3339Dates')]
    public function testRfc3339Date(string $createdAt, string $expectedDate)
    {
        $converter = new ResendPayloadConverter();

        $event = $converter->convert([
            'type' => 'email.delivered',
            'created_at' => $createdAt,
            'data' => [
                'email_id' => '172c41ce-ba6d-4281-8a7a-541faa725748',
                'to' => ['test@example.com'],
            ],
        ]);

        $this->assertSame($expectedDate, $event->getDate()->format('Y-m-d\TH:i:s.uP'));
    }

    public static function provideRfc3339Dates(): iterable
    {
        yield 'milliseconds' => ['2024-04-08T09:43:09.500Z', '2024-04-08T09:43:09.500000+00:00'];
        yield 'nanoseconds' => ['2024-04-08T09:43:09.123456789Z', '2024-04-08T09:43:09.123456+00:00'];
        yield 'no fraction' => ['2024-04-08T09:43:09Z', '2024-04-08T09:43:09.000000+00:00'];
        yield 'offset' => ['2024-04-08T11:43:09.123456789+02:00', '2024-04-08T11:43:09.123456+02:00'];
    }

    public function testInvalidDate()
    {
        $converter = new ResendPayloadConverter();

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Invalid date "yesterday".');

        $converter->convert([
            'type' => 'email.delivered',
            'created_at' => 'yesterday',
            'data' => [
                'email_id' => '172c41ce-ba6d-4281-8a7a-541faa725748',
                'to' => ['test@example.com'],
            ],
        ]);
    }
}
