<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Teneo\Tests\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Bridge\Teneo\RemoteEvent\TeneoPayloadConverter;
use Symfony\Component\Mailer\Bridge\Teneo\Webhook\TeneoRequestParser;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

#[Group('time-sensitive')]
class TeneoRequestParserTest extends AbstractRequestParserTestCase
{
    private const TIMESTAMP = 1796200000;
    private const ID = 'bat_01JDK8Z7Q4M9A1B2C3D4E5F6G7';

    public function testTheKeyIsTheDecodedSecretWithOrWithoutThePrefix()
    {
        $key = str_repeat('k', 32);
        $payload = file_get_contents(__DIR__.'/Fixtures/delivered.json');

        foreach (['whsec_'.base64_encode($key), base64_encode($key)] as $secret) {
            $request = $this->createSignedRequest($payload, [$this->sign($payload, $key)]);

            $this->assertCount(1, $this->createRequestParser()->parse($request, $secret));
        }
    }

    public function testTwoSignaturesAreAcceptedWhateverTheirOrder()
    {
        $payload = file_get_contents(__DIR__.'/Fixtures/delivered.json');
        $current = $this->sign($payload, $this->getKey());
        $previous = $this->sign($payload, str_repeat('p', 32));

        foreach ([[$current, $previous], [$previous, $current]] as $signatures) {
            $request = $this->createSignedRequest($payload, $signatures);

            $this->assertCount(1, $this->createRequestParser()->parse($request, $this->getSecret()));
        }
    }

    public function testASecretThatWasReplacedLongAgoIsRejected()
    {
        $payload = file_get_contents(__DIR__.'/Fixtures/delivered.json');
        $request = $this->createSignedRequest($payload, [$this->sign($payload, str_repeat('p', 32)), $this->sign($payload, str_repeat('q', 32))]);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('No signatures found matching the expected signature.');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    public function testRejectWrongSignature()
    {
        $payload = file_get_contents(__DIR__.'/Fixtures/delivered.json');
        $request = $this->createSignedRequest($payload, ['v1,'.base64_encode(random_bytes(32))]);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('No signatures found matching the expected signature.');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    public function testRejectModifiedBody()
    {
        $payload = file_get_contents(__DIR__.'/Fixtures/delivered.json');
        $request = $this->createSignedRequest($payload, [$this->sign($payload, $this->getKey())], str_replace('anna@example.net', 'mallory@example.net', $payload));

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('No signatures found matching the expected signature.');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    #[DataProvider('getMissingHeaders')]
    public function testRejectRequestWithAMissingHeader(string $header)
    {
        $request = $this->createRequest(file_get_contents(__DIR__.'/Fixtures/delivered.json'));
        $request->headers->remove($header);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Request does not match.');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    public static function getMissingHeaders(): iterable
    {
        yield ['webhook-id'];
        yield ['webhook-timestamp'];
        yield ['webhook-signature'];
    }

    #[DataProvider('getInvalidTimestamps')]
    public function testRejectInvalidTimestamp(string $timestamp)
    {
        $request = $this->createRequest(file_get_contents(__DIR__.'/Fixtures/delivered.json'));
        $request->headers->set('webhook-timestamp', $timestamp);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid timestamp.');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    public static function getInvalidTimestamps(): iterable
    {
        yield 'text' => ['soon'];
        yield 'float' => ['1796200000.5'];
        yield 'negative' => ['-1'];
    }

    public static function getStaleClockOffsets(): iterable
    {
        yield 'too old' => [301];
        yield 'too far in the future' => [-301];
    }

    #[DataProvider('getStaleClockOffsets')]
    public function testRejectSignedRequestWithStaleTimestamp(int $offset)
    {
        $request = $this->createRequest(file_get_contents(__DIR__.'/Fixtures/delivered.json'));
        ClockMock::withClockMock(self::TIMESTAMP + $offset);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Timestamp is outside the allowed time window.');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    public static function getToleratedClockOffsets(): iterable
    {
        yield 'at the past edge' => [300];
        yield 'at the future edge' => [-300];
    }

    #[DataProvider('getToleratedClockOffsets')]
    public function testAcceptSignedRequestWithinTolerance(int $offset)
    {
        $request = $this->createRequest(file_get_contents(__DIR__.'/Fixtures/delivered.json'));
        ClockMock::withClockMock(self::TIMESTAMP + $offset);

        $this->assertNotEmpty($this->createRequestParser()->parse($request, $this->getSecret()));
    }

    public function testTheTimestampIsCheckedAgainstTheGivenClock()
    {
        $request = $this->createRequest(file_get_contents(__DIR__.'/Fixtures/delivered.json'));
        ClockMock::withClockMock(self::TIMESTAMP + 86400);

        $parser = new TeneoRequestParser(new TeneoPayloadConverter(), new MockClock('@'.self::TIMESTAMP));

        $this->assertNotEmpty($parser->parse($request, $this->getSecret()));
    }

    public function testRequestWithAnEmptySecretIsRejected()
    {
        $request = $this->createRequest(file_get_contents(__DIR__.'/Fixtures/delivered.json'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        $this->createRequestParser()->parse($request, '');
    }

    public function testRequestWithASecretThatIsNotBase64IsRejected()
    {
        $request = $this->createRequest(file_get_contents(__DIR__.'/Fixtures/delivered.json'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The secret is not a valid base64 encoded key.');

        $this->createRequestParser()->parse($request, 'whsec_not base64!');
    }

    #[DataProvider('getMalformedPayloads')]
    public function testRejectSignedPayloadThatIsNotABatch(string $payload)
    {
        $request = $this->createRequest($payload);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Payload is malformed.');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    public static function getMalformedPayloads(): iterable
    {
        yield 'no events' => ['{"id":"bat_1"}'];
        yield 'empty events' => ['{"id":"bat_1","events":[]}'];
        yield 'events is not a list' => ['{"id":"bat_1","events":{"a":{"id":"evt_1"}}}'];
        yield 'events is not an array' => ['{"id":"bat_1","events":"evt_1"}'];
    }

    #[DataProvider('getMalformedEvents')]
    public function testRejectSignedBatchWithAMalformedEvent(string $event)
    {
        $request = $this->createRequest('{"id":"bat_1","events":['.$event.']}');

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('The payload is malformed.');

        $this->createRequestParser()->parse($request, $this->getSecret());
    }

    public static function getMalformedEvents(): iterable
    {
        yield 'not an object' => ['"evt_1"'];
        yield 'no type' => ['{"id":"evt_1","timestamp":"2026-12-02T07:52:26Z","data":{}}'];
        yield 'no data' => ['{"id":"evt_1","type":"message.delivered","timestamp":"2026-12-02T07:52:26Z"}'];
    }

    public function testAMixedBatchGivesOneEventPerEntry()
    {
        $events = $this->createRequestParser()->parse($this->createRequest(file_get_contents(__DIR__.'/Fixtures/batch.json')), $this->getSecret());

        $this->assertCount(7, $events);
        $this->assertSame(RemoteEvent::class, $events[5]::class);
        $this->assertSame(RemoteEvent::class, $events[6]::class);
    }

    public function testASignedBatchNeverEndsUpEmpty()
    {
        $events = $this->createRequestParser()->parse($this->createRequest(file_get_contents(__DIR__.'/Fixtures/test.json')), $this->getSecret());

        $this->assertCount(1, $events);
        $this->assertSame('webhook.test', $events[0]->getName());
    }

    protected function createRequestParser(): RequestParserInterface
    {
        return new TeneoRequestParser(new TeneoPayloadConverter());
    }

    protected function createRequest(string $payload): Request
    {
        return $this->createSignedRequest($payload, [$this->sign($payload, $this->getKey())]);
    }

    protected function getSecret(): string
    {
        return 'whsec_'.base64_encode($this->getKey());
    }

    private function getKey(): string
    {
        return str_repeat('t', 32);
    }

    private function sign(string $payload, string $key): string
    {
        return 'v1,'.base64_encode(hash_hmac('sha256', self::ID.'.'.self::TIMESTAMP.'.'.$payload, $key, true));
    }

    private function createSignedRequest(string $signedPayload, array $signatures, ?string $sentPayload = null): Request
    {
        ClockMock::withClockMock(self::TIMESTAMP);

        return Request::create('/', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_webhook-id' => self::ID,
            'HTTP_webhook-timestamp' => (string) self::TIMESTAMP,
            'HTTP_webhook-signature' => implode(' ', $signatures),
        ], $sentPayload ?? $signedPayload);
    }
}
