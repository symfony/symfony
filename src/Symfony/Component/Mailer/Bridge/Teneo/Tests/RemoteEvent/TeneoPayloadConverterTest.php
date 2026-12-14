<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Tests\RemoteEvent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Bridge\Teneo\RemoteEvent\TeneoPayloadConverter;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerDeliveryEvent;
use Symfony\Component\RemoteEvent\Event\Mailer\MailerEngagementEvent;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\RemoteEvent;

class TeneoPayloadConverterTest extends TestCase
{
    #[DataProvider('getMappedTypes')]
    public function testTheTypeIsMappedToAMailerEvent(string $type, string $class, string $name)
    {
        $event = (new TeneoPayloadConverter())->convert($this->createPayload($type));

        $this->assertInstanceOf($class, $event);
        $this->assertSame($name, $event->getName());
    }

    public static function getMappedTypes(): iterable
    {
        yield ['message.delivered', MailerDeliveryEvent::class, MailerDeliveryEvent::DELIVERED];
        yield ['message.bounced', MailerDeliveryEvent::class, MailerDeliveryEvent::BOUNCE];
        yield ['message.expired', MailerDeliveryEvent::class, MailerDeliveryEvent::BOUNCE];
        yield ['message.dropped', MailerDeliveryEvent::class, MailerDeliveryEvent::DROPPED];
        yield ['message.complained', MailerEngagementEvent::class, MailerEngagementEvent::SPAM];
        yield ['message.opened', MailerEngagementEvent::class, MailerEngagementEvent::OPEN];
        yield ['message.clicked', MailerEngagementEvent::class, MailerEngagementEvent::CLICK];
    }

    #[DataProvider('getUnmappedTypes')]
    public function testAnUnmappedTypeIsAPlainRemoteEvent(string $type)
    {
        $payload = $this->createPayload($type);
        $event = (new TeneoPayloadConverter())->convert($payload);

        $this->assertSame(RemoteEvent::class, $event::class);
        $this->assertSame($type, $event->getName());
        $this->assertSame('evt_1', $event->getId());
        $this->assertSame($payload, $event->getPayload());
    }

    public static function getUnmappedTypes(): iterable
    {
        yield ['webhook.test'];
        yield ['message.deferred'];
        yield ['something.else'];
    }

    public function testTheMessageIdWithoutItsAngleBracketsIsTheEventId()
    {
        $event = (new TeneoPayloadConverter())->convert($this->createPayload('message.delivered'));

        $this->assertSame('1.2@app.example.com', $event->getId());
        $this->assertSame('anna@example.net', $event->getRecipientEmail());
        $this->assertEquals(new \DateTimeImmutable('2026-12-02T07:52:26Z'), $event->getDate());
    }

    public function testTheEventIdIsUsedWhenThereIsNoMessageId()
    {
        $payload = $this->createPayload('message.delivered');
        $payload['data']['message']['message_id'] = null;

        $event = (new TeneoPayloadConverter())->convert($payload);

        $this->assertSame('evt_1', $event->getId());
        $this->assertSame('evt_1', $event->getMetadata()['event_id']);
    }

    public function testABounceCarriesTheSmtpResponseAndTheCategory()
    {
        $event = (new TeneoPayloadConverter())->convert($this->createPayload('message.bounced'));

        $this->assertSame('550 5.1.1 User unknown', $event->getReason());
        $this->assertSame(['event_id' => 'evt_1', 'relay_account' => 'orders', 'bounce_category' => 'bad-mailbox', 'bounce_permanent' => true, 'bounce_suppress' => true], $event->getMetadata());
    }

    public function testAnExpiryIsABounceThatIsNotPermanent()
    {
        $payload = $this->createPayload('message.expired');
        $payload['data']['bounce'] = ['category' => 'other', 'permanent' => false, 'suppress' => false];

        $event = (new TeneoPayloadConverter())->convert($payload);

        $this->assertSame(MailerDeliveryEvent::BOUNCE, $event->getName());
        $this->assertFalse($event->getMetadata()['bounce_permanent']);
        $this->assertFalse($event->getMetadata()['bounce_suppress']);
    }

    public function testADropCarriesTheReasonButNotTheDetail()
    {
        $event = (new TeneoPayloadConverter())->convert($this->createPayload('message.dropped'));

        $this->assertSame('recipient_blocked', $event->getReason());
        $this->assertStringNotContainsString('ACME', json_encode($event->getMetadata()));
    }

    public function testAComplaintHasNoRecipient()
    {
        $event = (new TeneoPayloadConverter())->convert($this->createPayload('message.complained'));

        $this->assertSame('', $event->getRecipientEmail());
        $this->assertSame('1.2@app.example.com', $event->getId());
    }

    public function testTheExtraHeadersAreTheMetadata()
    {
        $payload = $this->createPayload('message.delivered');
        $payload['data']['message']['headers'] = ['X-Order-Id' => '4821'];

        $event = (new TeneoPayloadConverter())->convert($payload);

        $this->assertSame('4821', $event->getMetadata()['X-Order-Id']);
    }

    #[DataProvider('getMappedTypes')]
    public function testTheTagsAndTheMetadataOfTheSenderAreOnEveryMailerEvent(string $type, string $class, string $name)
    {
        $payload = $this->createPayload($type);
        $payload['data']['message']['headers'] = ['X-Tag' => 'order, shipping,,', 'X-Metadata' => '{"customer":"c-1042","order":4821,"paid":true}'];

        $event = (new TeneoPayloadConverter())->convert($payload);

        $this->assertSame(['order', 'shipping'], $event->getTags());
        $this->assertSame('c-1042', $event->getMetadata()['customer']);
        $this->assertSame(4821, $event->getMetadata()['order']);
        $this->assertTrue($event->getMetadata()['paid']);
        $this->assertSame('evt_1', $event->getMetadata()['event_id']);
    }

    #[DataProvider('getEncodedTags')]
    public function testTheEncodedWordsOfTheTagsAreDecoded(string $header, array $tags)
    {
        $payload = $this->createDeliveredPayload();
        $payload['data']['message']['headers'] = ['X-Tag' => $header];

        $this->assertSame($tags, (new TeneoPayloadConverter())->convert($payload)->getTags());
    }

    public static function getEncodedTags(): iterable
    {
        yield 'one tag' => ['=?utf-8?Q?caf=C3=A9?=', ['café']];
        yield 'the comma is encoded as well' => ['=?utf-8?Q?order=2Ccaf=C3=A9=2Cgr=C3=B6=C3=9Fe?=', ['order', 'café', 'größe']];
        yield 'two encoded words on two lines' => ["=?utf-8?Q?caf=C3=A9=2Cgr=C3=B6?=\r\n =?utf-8?Q?=C3=9Fe?=", ['café', 'größe']];
        yield 'an underscore is a space' => ['=?UTF-8?q?new_order?=', ['new order']];
        yield 'base64' => ['=?utf-8?B?Y2Fmw6k=?=', ['café']];
        yield 'another charset' => ['=?iso-8859-1?Q?caf=E9?=', ['café']];
        yield 'an unknown charset stays as it is' => ['=?x-unknown?Q?caf=E9?=', ['=?x-unknown?Q?caf=E9?=']];
        yield 'plain text next to an encoded word' => ['order,=?utf-8?Q?caf=C3=A9?=', ['order', 'café']];
        yield 'no encoded word' => ['a=?b', ['a=?b']];
    }

    public function testFoldedHeadersAreUnfolded()
    {
        $payload = $this->createDeliveredPayload();
        $payload['data']['message']['headers'] = [
            'X-Tag' => "order 4821,new\r\n customer,gift\r\n =?utf-8?Q?wrap=2Ccaf=C3=A9?=",
            'X-Metadata' => "{\"note\":\"leave it at the\r\n door\"}",
        ];

        $event = (new TeneoPayloadConverter())->convert($payload);

        $this->assertSame(['order 4821', 'new customer', 'gift wrap', 'café'], $event->getTags());
        $this->assertSame('leave it at the door', $event->getMetadata()['note']);
    }

    public function testTheTwoHeadersAreNotRepeatedInTheMetadata()
    {
        $payload = $this->createDeliveredPayload();
        $payload['data']['message']['headers'] = ['X-Tag' => 'order', 'X-Metadata' => '{"customer":"c-1042"}', 'X-Order-Id' => '4821'];

        $this->assertSame(['X-Order-Id' => '4821', 'event_id' => 'evt_1', 'relay_account' => 'orders', 'customer' => 'c-1042'], (new TeneoPayloadConverter())->convert($payload)->getMetadata());
    }

    public function testTheHeaderNamesAreMatchedWithoutRegardToCase()
    {
        $payload = $this->createDeliveredPayload();
        $payload['data']['message']['headers'] = ['x-tag' => 'order', 'X-METADATA' => '{"customer":"c-1042"}'];

        $event = (new TeneoPayloadConverter())->convert($payload);

        $this->assertSame(['order'], $event->getTags());
        $this->assertSame(['event_id' => 'evt_1', 'relay_account' => 'orders', 'customer' => 'c-1042'], $event->getMetadata());
    }

    #[DataProvider('getUnusableMetadata')]
    public function testMetadataThatIsNotAJsonObjectStaysARawHeader(mixed $value)
    {
        $payload = $this->createDeliveredPayload();
        $payload['data']['message']['headers'] = ['X-Metadata' => $value];

        $event = (new TeneoPayloadConverter())->convert($payload);

        $this->assertSame(['X-Metadata' => $value, 'event_id' => 'evt_1', 'relay_account' => 'orders'], $event->getMetadata());
    }

    public static function getUnusableMetadata(): iterable
    {
        yield 'cut in the middle' => ['{"customer":"c-10'];
        yield 'not JSON' => ['customer=c-1042'];
        yield 'a list' => ['["a","b"]'];
        yield 'a string' => ['"text"'];
        yield 'a number' => ['42'];
        yield 'null' => ['null'];
        yield 'empty' => [''];
        yield 'not a string' => [['{"customer":"c-1042"}']];
    }

    public function testAnEmptyJsonObjectAddsNothing()
    {
        $payload = $this->createDeliveredPayload();
        $payload['data']['message']['headers'] = ['X-Metadata' => '{}'];

        $this->assertSame(['event_id' => 'evt_1', 'relay_account' => 'orders'], (new TeneoPayloadConverter())->convert($payload)->getMetadata());
    }

    public function testTheKeysOfTheSenderWinOverTheKeysOfTheBridge()
    {
        $payload = $this->createPayload('message.bounced');
        $payload['data']['message']['headers'] = ['X-Metadata' => '{"event_id":"mine","relay_account":"mine","bounce_category":"mine","order":"4821"}'];

        $metadata = (new TeneoPayloadConverter())->convert($payload)->getMetadata();

        $this->assertSame('mine', $metadata['event_id']);
        $this->assertSame('mine', $metadata['relay_account']);
        $this->assertSame('mine', $metadata['bounce_category']);
        $this->assertTrue($metadata['bounce_permanent']);
        $this->assertSame('4821', $metadata['order']);
    }

    public function testWithoutTheTwoHeadersThereAreNoTagsAndNoExtraMetadata()
    {
        $event = (new TeneoPayloadConverter())->convert($this->createDeliveredPayload());

        $this->assertSame([], $event->getTags());
        $this->assertSame(['event_id' => 'evt_1', 'relay_account' => 'orders'], $event->getMetadata());
    }

    public function testAnEmptyTagHeaderGivesNoTags()
    {
        $payload = $this->createDeliveredPayload();
        $payload['data']['message']['headers'] = ['X-Tag' => ' , '];

        $this->assertSame([], (new TeneoPayloadConverter())->convert($payload)->getTags());
    }

    public function testNullableDeliveryFields()
    {
        $payload = $this->createPayload('message.delivered');
        $payload['data']['delivery'] = ['sending_ip' => '203.0.113.24', 'smtp_response' => '250 OK', 'smtp_code' => null, 'enhanced_code' => null];

        $this->assertInstanceOf(MailerDeliveryEvent::class, (new TeneoPayloadConverter())->convert($payload));
    }

    public function testABounceWithoutADeliveryHasAnEmptyReason()
    {
        $payload = $this->createPayload('message.bounced');
        unset($payload['data']['delivery']);

        $this->assertSame('', (new TeneoPayloadConverter())->convert($payload)->getReason());
    }

    #[DataProvider('getMalformedPayloads')]
    public function testAMalformedPayloadIsAParseException(array $payload)
    {
        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('The payload is malformed.');

        (new TeneoPayloadConverter())->convert($payload);
    }

    public static function getMalformedPayloads(): iterable
    {
        $payload = ['id' => 'evt_1', 'type' => 'message.delivered', 'timestamp' => '2026-12-02T07:52:26Z', 'data' => []];

        yield 'empty' => [[]];

        foreach (['id', 'type', 'timestamp', 'data'] as $key) {
            yield 'no '.$key => [array_diff_key($payload, [$key => true])];
        }

        yield 'id is not a string' => [['id' => 1] + $payload];
        yield 'type is not a string' => [['type' => ['message.delivered']] + $payload];
        yield 'timestamp is not a string' => [['timestamp' => 1796200001] + $payload];
        yield 'data is not an array' => [['data' => 'text'] + $payload];
    }

    public function testAnInvalidDateIsAParseException()
    {
        $payload = $this->createPayload('message.delivered');
        $payload['timestamp'] = 'yesterday';

        $this->expectException(ParseException::class);
        $this->expectExceptionMessage('Invalid date "yesterday".');

        (new TeneoPayloadConverter())->convert($payload);
    }

    private function createDeliveredPayload(): array
    {
        $payload = $this->createPayload('message.delivered');
        unset($payload['data']['bounce']);

        return $payload;
    }

    private function createPayload(string $type): array
    {
        $data = match ($type) {
            'message.complained' => [
                'message' => ['message_id' => '<1.2@app.example.com>', 'headers' => []],
                'complaint' => ['source' => 'JMRP', 'feedback_type' => 'abuse', 'reported_at' => '2026-12-02T07:52:26Z', 'recipient_domain' => 'example.net'],
            ],
            'message.opened', 'message.clicked' => [
                'message' => ['message_id' => '<1.2@app.example.com>', 'to' => 'anna@example.net', 'relay_account' => 'orders', 'mail_class' => 'orders', 'headers' => []],
                'tracking' => ['classification' => 'person', 'reason' => 'default', 'ip' => '198.51.100.17', 'user_agent' => 'Mozilla/5.0', 'url' => 'https://www.example.com/orders/4821'],
            ],
            'webhook.test' => ['endpoint_id' => 'we_1'],
            default => [
                'message' => [
                    'message_id' => '<1.2@app.example.com>',
                    'from' => 'billing@example.com',
                    'to' => 'anna@example.net',
                    'relay_account' => 'orders',
                    'mail_class' => 'orders',
                    'queued_at' => '2026-12-02T07:52:20Z',
                    'headers' => [],
                ],
                'delivery' => ['sending_ip' => '203.0.113.24', 'smtp_response' => '550 5.1.1 User unknown', 'smtp_code' => 550, 'enhanced_code' => '5.1.1'],
                'bounce' => ['category' => 'bad-mailbox', 'permanent' => true, 'suppress' => true],
                'drop' => ['reason' => 'recipient_blocked', 'detail' => 'Recipient blocked by the ACME list'],
            ],
        };

        return ['id' => 'evt_1', 'type' => $type, 'timestamp' => '2026-12-02T07:52:26Z', 'data' => $data];
    }
}
