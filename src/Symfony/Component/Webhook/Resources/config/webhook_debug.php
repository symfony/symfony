<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Symfony\Component\RemoteEvent\Messenger\RemoteEventConsumedEvent;
use Symfony\Component\RemoteEvent\Messenger\RemoteEventUnhandledEvent;
use Symfony\Component\Webhook\DataCollector\InboundWebhookDataCollector;
use Symfony\Component\Webhook\DataCollector\OutboundWebhookDataCollector;
use Symfony\Component\Webhook\Event\WebhookReceivedEvent;
use Symfony\Component\Webhook\Event\WebhookRejectedEvent;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set('webhook.inbound_data_collector', InboundWebhookDataCollector::class)
            ->tag('data_collector', [
                'template' => '@WebProfiler/Collector/inbound_webhook.html.twig',
                'id' => 'inbound_webhook',
            ])
            ->tag('kernel.event_listener', ['event' => WebhookReceivedEvent::class, 'method' => 'onReceived'])
            ->tag('kernel.event_listener', ['event' => WebhookRejectedEvent::class, 'method' => 'onRejected'])
            ->tag('kernel.event_listener', ['event' => RemoteEventConsumedEvent::class, 'method' => 'onConsumed'])
            ->tag('kernel.event_listener', ['event' => RemoteEventUnhandledEvent::class, 'method' => 'onUnhandled'])
            ->tag('kernel.reset', ['method' => 'reset'])
            ->tag('container.remove_if_missing', ['service' => 'profiler'])

        ->set('webhook.outbound_data_collector', OutboundWebhookDataCollector::class)
            ->args([service('webhook.transport.traceable')])
            ->tag('data_collector', [
                'template' => '@WebProfiler/Collector/outbound_webhook.html.twig',
                'id' => 'outbound_webhook',
            ])
            ->tag('kernel.reset', ['method' => 'reset'])
            ->tag('container.remove_if_missing', ['service' => 'profiler'])
    ;
};
