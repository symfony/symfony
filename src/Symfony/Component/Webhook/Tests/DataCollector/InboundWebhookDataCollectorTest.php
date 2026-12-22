<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Tests\DataCollector;

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RemoteEvent\Exception\UnhandledRemoteEventException;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventConsumedEvent;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventUnhandledEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\Webhook\DataCollector\InboundWebhookDataCollector;
use Symfony\Component\Webhook\Event\WebhookReceivedEvent;
use Symfony\Component\Webhook\Event\WebhookRejectedEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

class InboundWebhookDataCollectorTest extends TestCase
{
    public function testCollectsDeliveries()
    {
        $collector = new InboundWebhookDataCollector();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WebhookReceivedEvent::class, $collector->onReceived(...));
        $dispatcher->addListener(WebhookRejectedEvent::class, $collector->onRejected(...));

        $request = Request::create('/webhook/github', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json']);
        $issues = new RemoteEvent('issues', 'id1', ['action' => 'opened']);
        $star = new RemoteEvent('star', 'id2', []);

        $dispatcher->dispatch(new WebhookReceivedEvent('github', 'abc', $request, [$issues, $star]));
        $dispatcher->dispatch(new WebhookRejectedEvent('stripe', 'def', $request, new RejectWebhookException(401, 'Invalid signature.')));
        // a parser returns no remote event for the deliveries that need no consumer, like the intermediate statuses of a message
        $dispatcher->dispatch(new WebhookReceivedEvent('twilio', 'ghi', $request, []));

        $collector->collect($request, new Response());
        $collector->lateCollect();

        $deliveries = $collector->getDeliveries();
        $this->assertCount(3, $deliveries);

        $this->assertSame('github', $deliveries[0]['type']);
        $this->assertSame('abc', $deliveries[0]['delivery_id']);
        $this->assertSame('received', $deliveries[0]['status']);
        $this->assertNull($deliveries[0]['reason']);
        $this->assertSame('POST', $deliveries[0]['method']);
        $this->assertSame('application/json', $deliveries[0]['content_type']);
        $this->assertCount(2, $deliveries[0]['remote_events']);
        $this->assertSame('issues', $deliveries[0]['remote_events'][0]['name']);
        $this->assertSame('id1', $deliveries[0]['remote_events'][0]['id']);
        $this->assertInstanceOf(Data::class, $deliveries[0]['remote_events'][0]['payload']);

        $this->assertSame('stripe', $deliveries[1]['type']);
        $this->assertSame('rejected', $deliveries[1]['status']);
        $this->assertSame('Invalid signature.', $deliveries[1]['reason']);
        $this->assertSame([], $deliveries[1]['remote_events']);

        $this->assertSame('twilio', $deliveries[2]['type']);
        $this->assertSame('received', $deliveries[2]['status']);
        $this->assertSame([], $deliveries[2]['remote_events']);

        $this->assertSame([], $collector->getConsumptions());
        $this->assertSame(1, $collector->getRejectedCount());
        $this->assertSame(0, $collector->getUnhandledCount());
    }

    public function testCollectsConsumerResults()
    {
        if (!class_exists(RemoteEventConsumedEvent::class)) {
            $this->markTestSkipped('The consumer events require symfony/remote-event 8.3 or higher.');
        }

        $collector = new InboundWebhookDataCollector();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(RemoteEventConsumedEvent::class, $collector->onConsumed(...));
        $dispatcher->addListener(RemoteEventUnhandledEvent::class, $collector->onUnhandled(...));

        $issues = new RemoteEvent('issues', 'id1', ['action' => 'opened']);
        $star = new RemoteEvent('star', 'id2', []);

        $dispatcher->dispatch(new RemoteEventConsumedEvent('github', $issues));
        $dispatcher->dispatch(new RemoteEventUnhandledEvent('github', $star, new UnhandledRemoteEventException($star)));

        $collector->collect(new Request(), new Response());
        $collector->lateCollect();

        $this->assertSame([], $collector->getDeliveries());

        $this->assertSame([
            ['type' => 'github', 'status' => 'consumed', 'reason' => null, 'name' => 'issues', 'id' => 'id1'],
            ['type' => 'github', 'status' => 'unhandled', 'reason' => 'The remote event "star" was not handled.', 'name' => 'star', 'id' => 'id2'],
        ], $collector->getConsumptions());

        $this->assertSame(0, $collector->getRejectedCount());
        $this->assertSame(1, $collector->getUnhandledCount());
    }

    public function testIsEmptyWithoutWebhooks()
    {
        $collector = new InboundWebhookDataCollector();
        $collector->lateCollect();

        $this->assertSame([], $collector->getDeliveries());
        $this->assertSame([], $collector->getConsumptions());
        $this->assertSame(0, $collector->getRejectedCount());
        $this->assertSame(0, $collector->getUnhandledCount());
    }

    public function testReset()
    {
        $collector = new InboundWebhookDataCollector();
        $collector->onRejected(new WebhookRejectedEvent('github', 'abc', new Request(), new RejectWebhookException(401, 'Invalid signature.')));
        $collector->lateCollect();
        $this->assertCount(1, $collector->getDeliveries());

        $collector->reset();
        $collector->lateCollect();

        $this->assertSame([], $collector->getDeliveries());
    }

    public function testSurvivesSerialization()
    {
        $collector = new InboundWebhookDataCollector();
        $collector->onReceived(new WebhookReceivedEvent('github', 'abc', new Request(), [new RemoteEvent('issues', 'id1', ['action' => 'opened'])]));
        $collector->lateCollect();

        $collector = unserialize(serialize($collector));

        $this->assertSame('abc', $collector->getDeliveries()[0]['delivery_id']);
        $this->assertSame('issues', $collector->getDeliveries()[0]['remote_events'][0]['name']);
    }
}
