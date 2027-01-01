<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mailer\Bridge\Sendgrid\Tests\Webhook;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Bridge\Sendgrid\RemoteEvent\SendgridPayloadConverter;
use Symfony\Component\Mailer\Bridge\Sendgrid\Webhook\SendgridRequestParser;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Test\AbstractRequestParserTestCase;

/**
 * @author WoutervanderLoop.nl <info@woutervanderloop.nl>
 */
class SendgridUnsignedRequestParserTest extends AbstractRequestParserTestCase
{
    protected function createRequestParser(): RequestParserInterface
    {
        return new SendgridRequestParser(new SendgridPayloadConverter());
    }

    /**
     * @see https://github.com/sendgrid/sendgrid-php/blob/9335dca98bc64456a72db73469d1dd67db72f6ea/test/unit/EventWebhookTest.php#L20
     */
    protected function createRequest(string $payload): Request
    {
        return Request::create('/', 'POST', [], [], [], [
            'Content-Type' => 'application/json',
        ], str_replace("\n", "\r\n", $payload));
    }

    public function testUnsupportedEventDoesNotDiscardTheOtherEventsOfTheBatch()
    {
        $events = $this->createRequestParser()->parse($this->createBatchRequest('group_resubscribe', 'delivered', 'open'), '');

        $this->assertSame(['delivered', 'open'], \array_map(static fn ($event) => $event->getName(), $events));
    }

    public function testAccountEventDoesNotDiscardTheOtherEventsOfTheBatch()
    {
        $account = ['event' => 'account_status_change', 'sg_event_id' => 'account-event-id', 'timestamp' => 1709142428, 'type' => 'compliance_suspend'];
        $bounce = ['email' => 'hello@world.com', 'event' => 'bounce', 'sg_event_id' => 'event-id', 'sg_message_id' => 'message-id', 'timestamp' => 1709142428];

        foreach ([[$account, $bounce], [$bounce, $account]] as $batch) {
            $events = $this->createRequestParser()->parse($this->createRequest(json_encode($batch)), '');

            $this->assertSame(['bounce'], \array_map(static fn ($event) => $event->getName(), $events));
        }
    }

    public function testEmptyBatch()
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Payload is malformed.');

        $this->createRequestParser()->parse($this->createRequest('[]'), '');
    }

    public function testBatchWithUnsupportedEventsOnly()
    {
        $this->expectException(RejectWebhookException::class);
        $this->expectExceptionMessage('Unsupported event "group_resubscribe".');

        $this->createRequestParser()->parse($this->createBatchRequest('group_resubscribe', 'group_resubscribe'), '');
    }

    private function createBatchRequest(string ...$events): Request
    {
        return $this->createRequest(json_encode(\array_map(static fn ($event) => [
            'email' => 'hello@world.com',
            'event' => $event,
            'sg_event_id' => 'event-id',
            'sg_message_id' => 'message-id',
            'timestamp' => 1600112492,
        ], $events)));
    }
}
