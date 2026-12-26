<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Webhook\Controller;

use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Event\WebhookReceivedEvent;
use Symfony\Component\Webhook\Event\WebhookRejectedEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Messenger\WebhookDeliveryStamp;

/**
 * Receives webhooks from a variety of third-party providers.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @internal
 */
final class WebhookController
{
    public function __construct(
        /** @var array<string, array{parser: RequestParserInterface, secret: string, bus?: MessageBusInterface}> $parsers */
        private readonly array $parsers,
        private readonly MessageBusInterface $bus,
        private readonly ?EventDispatcherInterface $dispatcher = null,
    ) {
    }

    public function handle(string $type, Request $request): Response
    {
        if (!isset($this->parsers[$type])) {
            return new Response('No webhook parser found for the type given in the URL.', 404, ['Content-Type' => 'text/plain']);
        }
        /** @var RequestParserInterface $parser */
        $parser = $this->parsers[$type]['parser'];
        $deliveryId = bin2hex(random_bytes(16));

        try {
            $events = $parser->parse($request, $this->parsers[$type]['secret']);
        } catch (RejectWebhookException $e) {
            $this->dispatcher?->dispatch(new WebhookRejectedEvent($type, $deliveryId, $request, $e));

            throw $e;
        }

        $events = match (true) {
            !$events => [],
            \is_array($events) => array_values($events),
            default => [$events],
        };

        // a parser returns no remote event for the deliveries it doesn't need to consume, like the intermediate statuses of a message;
        // the event is dispatched before the bus, so that its listeners know about the delivery even when a sync consumer fails
        $this->dispatcher?->dispatch(new WebhookReceivedEvent($type, $deliveryId, $request, $events));

        if (!$events) {
            return $parser->createRejectedResponse('Unable to parse the webhook payload.', $request);
        }

        $bus = $this->parsers[$type]['bus'] ?? $this->bus;

        foreach ($events as $event) {
            $bus->dispatch(new ConsumeRemoteEventMessage($type, $event), [new WebhookDeliveryStamp($type, $deliveryId)]);
        }

        return $parser->createSuccessfulResponse($request);
    }
}
