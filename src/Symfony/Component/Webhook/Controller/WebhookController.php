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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Event\WebhookReceivedEvent;
use Symfony\Component\Webhook\Event\WebhookRejectedEvent;
use Symfony\Component\Webhook\Exception\RejectWebhookException;
use Symfony\Component\Webhook\Messenger\WebhookDeliveryStamp;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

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
        /** @var array<string, array{parser: RequestParserInterface, secret: string}> $parsers */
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
            $this->dispatcher?->dispatch(new WebhookRejectedEvent($type, $deliveryId, $request, $e->getMessage(), $e));

            throw $e;
        }

        if (!$events) {
            $reason = 'Unable to parse the webhook payload.';
            $this->dispatcher?->dispatch(new WebhookRejectedEvent($type, $deliveryId, $request, $reason));

            return $parser->createRejectedResponse($reason, $request);
        }

        $events = \is_array($events) ? array_values($events) : [$events];

        foreach ($events as $event) {
            $this->bus->dispatch(new ConsumeRemoteEventMessage($type, $event), [new WebhookDeliveryStamp($type, $deliveryId)]);
        }

        $this->dispatcher?->dispatch(new WebhookReceivedEvent($type, $deliveryId, $request, $events));

        return $parser->createSuccessfulResponse($request);
    }
}
