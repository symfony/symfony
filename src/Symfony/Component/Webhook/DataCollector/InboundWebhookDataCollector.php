<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\DataCollector;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Symfony\Component\HttpKernel\DataCollector\LateDataCollectorInterface;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventConsumedEvent;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventUnhandledEvent;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Event\WebhookReceivedEvent;
use Symfony\Component\Webhook\Event\WebhookRejectedEvent;

/**
 * Collects the inbound webhook deliveries of a request and what the consumers did with their remote events.
 *
 * Consumer results only show up when the remote events are consumed during the request, that is with a synchronous transport.
 * They also require symfony/remote-event 8.3 or higher.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 *
 * @final
 */
class InboundWebhookDataCollector extends DataCollector implements LateDataCollectorInterface
{
    private const string STATUS_RECEIVED = 'received';
    private const string STATUS_REJECTED = 'rejected';
    private const string STATUS_CONSUMED = 'consumed';
    private const string STATUS_UNHANDLED = 'unhandled';

    /**
     * @var list<array<string, mixed>>
     */
    private array $deliveries = [];

    /**
     * @var list<array<string, mixed>>
     */
    private array $consumptions = [];

    /**
     * @internal
     */
    public function onReceived(WebhookReceivedEvent $event): void
    {
        $this->deliveries[] = [
            'type' => $event->getType(),
            'delivery_id' => $event->getDeliveryId(),
            'status' => self::STATUS_RECEIVED,
            'reason' => null,
            'method' => $event->getRequest()->getMethod(),
            'content_type' => $event->getRequest()->headers->get('Content-Type'),
            'remote_events' => array_map($this->describe(...), $event->getRemoteEvents()),
        ];
    }

    /**
     * @internal
     */
    public function onRejected(WebhookRejectedEvent $event): void
    {
        $this->deliveries[] = [
            'type' => $event->getType(),
            'delivery_id' => $event->getDeliveryId(),
            'status' => self::STATUS_REJECTED,
            'reason' => $event->getException()->getMessage(),
            'method' => $event->getRequest()->getMethod(),
            'content_type' => $event->getRequest()->headers->get('Content-Type'),
            'remote_events' => [],
        ];
    }

    /**
     * @internal
     */
    public function onConsumed(RemoteEventConsumedEvent $event): void
    {
        $this->consumptions[] = ['type' => $event->getType(), 'status' => self::STATUS_CONSUMED, 'reason' => null, 'name' => $event->getEvent()->getName(), 'id' => $event->getEvent()->getId()];
    }

    /**
     * @internal
     */
    public function onUnhandled(RemoteEventUnhandledEvent $event): void
    {
        $this->consumptions[] = ['type' => $event->getType(), 'status' => self::STATUS_UNHANDLED, 'reason' => $event->getException()->getMessage(), 'name' => $event->getEvent()->getName(), 'id' => $event->getEvent()->getId()];
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
    }

    public function lateCollect(): void
    {
        $this->data = [
            'deliveries' => $this->deliveries,
            'consumptions' => $this->consumptions,
        ];
    }

    public function reset(): void
    {
        $this->data = [];
        $this->deliveries = [];
        $this->consumptions = [];
    }

    public function getName(): string
    {
        return 'inbound_webhook';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getDeliveries(): array
    {
        return $this->data['deliveries'] ?? [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getConsumptions(): array
    {
        return $this->data['consumptions'] ?? [];
    }

    public function getRejectedCount(): int
    {
        return \count(array_filter($this->getDeliveries(), static fn (array $delivery): bool => self::STATUS_REJECTED === $delivery['status']));
    }

    public function getUnhandledCount(): int
    {
        return \count(array_filter($this->getConsumptions(), static fn (array $consumption): bool => self::STATUS_UNHANDLED === $consumption['status']));
    }

    /**
     * @return array{name: string, id: string, payload: mixed}
     */
    private function describe(RemoteEvent $event): array
    {
        return [
            'name' => $event->getName(),
            'id' => $event->getId(),
            'payload' => $this->cloneVar($event->getPayload()),
        ];
    }
}
