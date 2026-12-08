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

class InboundWebhookDataCollectorTest extends TestCase
{
    public function testCollectsDeliveries()
    {
        $collector = new InboundWebhookDataCollector();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(WebhookReceivedEvent::class, $collector->onReceived(...));
        $dispatcher->addListener(WebhookRejectedEvent::class, $collector->onRejected(...));

        $request = Request::create('/webhook/github', 'POST', server: ['CONTENT_TYPE' => 'application/json']);
        $issues = new RemoteEvent('issues', 'id1', ['action' => 'opened']);
        $star = new RemoteEvent('star', 'id2', []);

        $dispatcher->dispatch(new WebhookReceivedEvent('github', 'abc', $request, [$issues, $star]));
        $dispatcher->dispatch(new WebhookRejectedEvent('stripe', 'def', $request, 'Invalid signature.'));

        $collector->collect($request, new Response());
        $collector->lateCollect();

        $deliveries = $collector->getDeliveries();
        $this->assertCount(2, $deliveries);

        $this->assertSame('github', $deliveries[0]['type']);
        $this->assertSame('abc', $deliveries[0]['delivery_id']);
        $this->assertSame(InboundWebhookDataCollector::STATUS_RECEIVED, $deliveries[0]['status']);
        $this->assertNull($deliveries[0]['reason']);
        $this->assertSame('POST', $deliveries[0]['method']);
        $this->assertSame('application/json', $deliveries[0]['content_type']);
        $this->assertCount(2, $deliveries[0]['remote_events']);
        $this->assertSame('issues', $deliveries[0]['remote_events'][0]['name']);
        $this->assertSame('id1', $deliveries[0]['remote_events'][0]['id']);
        $this->assertInstanceOf(Data::class, $deliveries[0]['remote_events'][0]['payload']);

        $this->assertSame('stripe', $deliveries[1]['type']);
        $this->assertSame(InboundWebhookDataCollector::STATUS_REJECTED, $deliveries[1]['status']);
        $this->assertSame('Invalid signature.', $deliveries[1]['reason']);
        $this->assertSame([], $deliveries[1]['remote_events']);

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

        $consumptions = $collector->getConsumptions();
        $this->assertCount(2, $consumptions);
        $this->assertSame(InboundWebhookDataCollector::STATUS_CONSUMED, $consumptions[0]['status']);
        $this->assertSame('issues', $consumptions[0]['name']);
        $this->assertSame(InboundWebhookDataCollector::STATUS_UNHANDLED, $consumptions[1]['status']);
        $this->assertSame('star', $consumptions[1]['name']);
        $this->assertSame('The remote event "star" was not handled.', $consumptions[1]['reason']);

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
        $collector->onRejected(new WebhookRejectedEvent('github', 'abc', new Request(), 'Invalid signature.'));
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
