<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailway\Tests\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Bridge\Mailway\RemoteEvent\MailwayPayloadConverter;
use Symfony\Component\Mailer\Bridge\Mailway\Webhook\MailwayRequestParser;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

#[Group('time-sensitive')]
class MailwayRequestParserTest extends AbstractRequestParserTestCase
{
    private const SECRET = 'secret';
    private const TIMESTAMP = 1793567116;

    #[DataProvider('getStaleClockOffsets')]
    public function testStaleTimestampIsRejected(int $offset)
    {
        $request = $this->createRequest($this->getPayload());
        ClockMock::withClockMock(self::TIMESTAMP + $offset);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Timestamp is outside the allowed time window.');

        $this->createRequestParser()->parse($request, self::SECRET);
    }

    public static function getStaleClockOffsets(): iterable
    {
        yield 'too old' => [301];
        yield 'too far in the future' => [-301];
    }

    #[DataProvider('getToleratedClockOffsets')]
    public function testTimestampWithinTheToleranceIsAccepted(int $offset)
    {
        $request = $this->createRequest($this->getPayload());
        ClockMock::withClockMock(self::TIMESTAMP + $offset);

        $this->assertNotNull($this->createRequestParser()->parse($request, self::SECRET));
    }

    public static function getToleratedClockOffsets(): iterable
    {
        yield 'at the past edge' => [300];
        yield 'at the future edge' => [-300];
    }

    public function testTheTimestampIsCheckedAgainstTheGivenClock()
    {
        $request = $this->createRequest($this->getPayload());
        ClockMock::withClockMock(self::TIMESTAMP + 86400);

        $parser = new MailwayRequestParser(new MailwayPayloadConverter(), new MockClock('@'.self::TIMESTAMP));

        $this->assertNotNull($parser->parse($request, self::SECRET));
    }

    #[DataProvider('getSignaturePositions')]
    public function testAnyMatchingSignatureIsAccepted(string $format)
    {
        $request = $this->createRequest($this->getPayload());
        [$timestamp, $signature] = explode(',', $request->headers->get('X-Mailway-Signature'));
        $request->headers->set('X-Mailway-Signature', \sprintf($format, $timestamp, $signature, 'v1='.str_repeat('0', 64)));

        $this->assertNotNull($this->createRequestParser()->parse($request, self::SECRET));
    }

    public static function getSignaturePositions(): iterable
    {
        yield 'first' => ['%1$s,%2$s,%3$s'];
        yield 'last' => ['%1$s,%3$s,%2$s'];
        yield 'after a space' => ['%1$s, %2$s'];
    }

    public function testAnotherSecretIsRejected()
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid signature.');

        $this->createRequestParser()->parse($this->createRequest($this->getPayload()), 'another-secret');
    }

    public function testAChangedBodyIsRejected()
    {
        $headers = $this->createRequest($this->getPayload())->headers;
        $request = $this->createRequest(str_replace('customer@', 'attacker@', $this->getPayload()));
        $request->headers->replace($headers->all());

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid signature.');

        $this->createRequestParser()->parse($request, self::SECRET);
    }

    #[DataProvider('getMalformedSignatures')]
    public function testMalformedSignatureIsRejected(string $signature)
    {
        $request = $this->createRequest($this->getPayload());
        $request->headers->set('X-Mailway-Signature', $signature);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Invalid signature.');

        $this->createRequestParser()->parse($request, self::SECRET);
    }

    public static function getMalformedSignatures(): iterable
    {
        yield 'empty' => [''];
        yield 'no timestamp' => ['v1=5257a869e7'];
        yield 'timestamp is not a number' => ['t=now,v1=5257a869e7'];
        yield 'no signature' => ['t='.self::TIMESTAMP];
        yield 'empty signature' => ['t='.self::TIMESTAMP.',v1='];
    }

    #[DataProvider('getOtherRequests')]
    public function testOtherRequestIsRejected(\Closure $change)
    {
        $request = $this->createRequest($this->getPayload());
        $change($request);

        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Request does not match.');

        $this->createRequestParser()->parse($request, self::SECRET);
    }

    public static function getOtherRequests(): iterable
    {
        yield 'no signature' => [static fn (Request $request) => $request->headers->remove('X-Mailway-Signature')];
        yield 'not a POST' => [static fn (Request $request) => $request->setMethod('PUT')];
    }

    public function testABodyThatIsNotJsonIsRejected()
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Request does not match.');

        $this->createRequestParser()->parse($this->createRequest('mail.delivered'), self::SECRET);
    }

    public function testMalformedPayloadIsRejected()
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Payload is malformed.');

        $this->createRequestParser()->parse($this->createRequest('{"id":"we.01kx0q8d2e3f4g5h6j7k8m9n0r"}'), self::SECRET);
    }

    public function testEmptySecretIsRefused()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A non-empty secret is required.');

        $this->createRequestParser()->parse($this->createRequest($this->getPayload()), '');
    }

    protected function createRequestParser(): RequestParserInterface
    {
        return new MailwayRequestParser(new MailwayPayloadConverter());
    }

    protected function getSecret(): string
    {
        return self::SECRET;
    }

    protected function createRequest(string $payload): Request
    {
        ClockMock::withClockMock(self::TIMESTAMP);

        return Request::create('/', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_MAILWAY_SIGNATURE' => 't='.self::TIMESTAMP.',v1='.hash_hmac('sha256', self::TIMESTAMP.'.'.$payload, self::SECRET),
        ], $payload);
    }

    private function getPayload(): string
    {
        return file_get_contents(__DIR__.'/Fixtures/delivered.json');
    }
}
