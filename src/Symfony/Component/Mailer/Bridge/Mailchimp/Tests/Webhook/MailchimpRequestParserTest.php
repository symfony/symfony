<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Mailchimp\Tests\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Bridge\Mailchimp\RemoteEvent\MailchimpPayloadConverter;
use Symfony\Component\Mailer\Bridge\Mailchimp\Webhook\MailchimpRequestParser;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

class MailchimpRequestParserTest extends AbstractRequestParserTestCase
{
    protected function createRequestParser(): RequestParserInterface
    {
        return new MailchimpRequestParser(new MailchimpPayloadConverter());
    }

    protected function createRequest(string $payload): Request
    {
        $decodedPayload = json_decode($payload, true, 512, \JSON_THROW_ON_ERROR);
        $mandrillSignature = $decodedPayload['X-Mandrill-Signature'] ?? '';
        $formData = ['mandrill_events' => json_encode($decodedPayload['mandrill_events'], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE)];

        $request = Request::create('/', 'POST', $formData, [], [], [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);
        $request->headers->set('X-Mandrill-Signature', $mandrillSignature);

        return $request;
    }

    protected function getSecret(): string
    {
        return 'key-0p6mqbf74lb20gzq9f4dhpn9rg3zyk26';
    }

    public function testEmptyWebhookCheck()
    {
        $request = Request::create('/', 'POST', ['mandrill_events' => '[]'], [], [], [
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);
        // Mailchimp signs empty-check requests with the literal secret 'test-webhook'
        $request->headers->set('X-Mandrill-Signature', 'QANhYzyeonX51wyzKImgnLZ27CE=');

        $parser = $this->createRequestParser();

        try {
            $parser->parse($request, $this->getSecret());
            $this->fail('A RejectWebhookException with a 200 status code should have been thrown.');
        } catch (RejectWebhookException $e) {
            $this->assertSame(200, $e->getStatusCode());
        }
    }

    public function testSuccessfulResponseIsA200()
    {
        $this->assertSame(200, $this->createRequestParser()->createSuccessfulResponse()->getStatusCode());
    }

    #[DataProvider('provideUnusableEvents')]
    public function testUnusableEventDoesNotDiscardTheOtherEventsOfTheBatch(array $unusableEvent)
    {
        $request = $this->createBatchRequest($unusableEvent, self::getEvent('delivered'), $unusableEvent, self::getEvent('opens'));

        $events = $this->createRequestParser()->parse($request, $this->getSecret());

        $this->assertSame(['delivered', 'open'], \array_map(static fn ($event) => $event->getName(), $events));
    }

    public static function provideUnusableEvents(): iterable
    {
        yield from self::provideIgnoredEvents();
        yield 'unsupported event' => [['event' => 'unknown'] + self::getEvent('opens')];
    }

    #[DataProvider('provideIgnoredEvents')]
    public function testBatchWithIgnoredEventsOnlyIsAnsweredWithA200(array $ignoredEvent)
    {
        try {
            $this->createRequestParser()->parse($this->createBatchRequest($ignoredEvent, $ignoredEvent), $this->getSecret());
            $this->fail('A RejectWebhookException with a 200 status code should have been thrown.');
        } catch (RejectWebhookException $e) {
            $this->assertSame(200, $e->getStatusCode());
        }
    }

    public static function provideIgnoredEvents(): iterable
    {
        yield 'open with an empty msg' => [['msg' => []] + self::getEvent('opens')];
        yield 'sync event' => [['ts' => 1365109999, 'type' => 'denylist', 'action' => 'add']];
    }

    public function testBatchWithUnsupportedEventsOnlyIsRejected()
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Unsupported event "unknown".');

        $this->createRequestParser()->parse($this->createBatchRequest(['event' => 'unknown'] + self::getEvent('opens')), $this->getSecret());
    }

    public function testSentEventWithoutBounceDetails()
    {
        $event = self::getEvent('send');
        $event['msg'] = array_diff_key($event['msg'], ['diag' => true, 'bounce_description' => true, 'smtp_events' => true]);

        [$event] = $this->createRequestParser()->parse($this->createBatchRequest($event), $this->getSecret());

        $this->assertSame('received', $event->getName());
        $this->assertSame('', $event->getReason());
    }

    public function testBounceEventWithoutTagsAndMetadata()
    {
        $event = self::getEvent('hard_bounce');
        $event['msg'] = array_diff_key($event['msg'], ['tags' => true, 'metadata' => true]);

        [$event] = $this->createRequestParser()->parse($this->createBatchRequest($event), $this->getSecret());

        $this->assertSame('hard bounce', $event->getReason());
        $this->assertSame([], $event->getTags());
        $this->assertSame([], $event->getMetadata());
    }

    private static function getEvent(string $fixture): array
    {
        return json_decode(file_get_contents(__DIR__.'/Fixtures/'.$fixture.'.json'), true)['mandrill_events'][0];
    }

    private function createBatchRequest(array ...$events): Request
    {
        $signedData = 'http://localhost/mandrill_events'.json_encode($events, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return $this->createRequest(json_encode([
            'mandrill_events' => $events,
            'X-Mandrill-Signature' => base64_encode(hash_hmac('sha1', $signedData, $this->getSecret(), true)),
        ]));
    }
}
