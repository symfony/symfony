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

use Symfony\Component\Webhook\Client\RequestParser;
use Symfony\Component\Webhook\Client\RequestParserInterface;
use Symfony\Component\Webhook\Controller\WebhookController;
use Symfony\Component\Webhook\Messenger\SendWebhookHandler;
use Symfony\Component\Webhook\Server\HeadersConfigurator;
use Symfony\Component\Webhook\Server\HeaderSignatureConfigurator;
use Symfony\Component\Webhook\Server\JsonBodyConfigurator;
use Symfony\Component\Webhook\Server\NativeJsonPayloadSerializer;
use Symfony\Component\Webhook\Server\SerializerPayloadSerializer;
use Symfony\Component\Webhook\Server\TraceableTransport;
use Symfony\Component\Webhook\Server\Transport;
use Symfony\Component\Webhook\Test\RequestFactory;

return static function (ContainerConfigurator $container) {
    $container->services()
        ->set('webhook.transport', Transport::class)
            ->args([
                abstract_arg('http client'),
                service('webhook.headers_configurator'),
                service('webhook.body_configurator.json'),
                service('webhook.signer'),
            ])

        ->set('webhook.headers_configurator', HeadersConfigurator::class)
            ->args([
                abstract_arg('event header name'),
                abstract_arg('id header name'),
                abstract_arg('timestamp header name'),
                service('clock')->nullOnInvalid(),
                abstract_arg('signature format'),
            ])

        ->set('webhook.body_configurator.json', JsonBodyConfigurator::class)
            ->args([
                abstract_arg('payload serializer'),
                abstract_arg('signature format'),
            ])

        ->set('webhook.payload_serializer.json', NativeJsonPayloadSerializer::class)

        ->set('webhook.payload_serializer.serializer', SerializerPayloadSerializer::class)
            ->args([
                service('serializer'),
            ])
            ->tag('container.remove_if_missing', ['service' => 'serializer'])

        ->set('webhook.signer', HeaderSignatureConfigurator::class)
            ->args([
                abstract_arg('signing algorithm'),
                abstract_arg('signature header name'),
                abstract_arg('signature format'),
                abstract_arg('timestamp header name'),
            ])

        ->set('webhook.messenger.send_handler', SendWebhookHandler::class)
            ->args([
                service('webhook.transport'),
            ])
            ->tag('messenger.message_handler')

        ->set('webhook.request_parser', RequestParser::class)
            ->args([
                abstract_arg('signing algorithm'),
                abstract_arg('signature header name'),
                abstract_arg('event header name'),
                abstract_arg('id header name'),
                abstract_arg('timestamp header name'),
                abstract_arg('signature format'),
                abstract_arg('timestamp tolerance'),
                service('clock')->nullOnInvalid(),
            ])
        ->alias(RequestParser::class, 'webhook.request_parser')
            ->deprecate('symfony/webhook', '8.2', 'The "%alias_id%" alias is deprecated, use the "webhook.request_parser" service, or #[Target(\'webhook\')] with "'.RequestParserInterface::class.'", instead.')

        ->set('webhook.controller', WebhookController::class)
            ->public()
            ->args([
                abstract_arg('user defined parsers'),
                abstract_arg('message bus'),
                service('event_dispatcher')->nullOnInvalid(),
            ])

        ->set('webhook.transport.traceable', TraceableTransport::class)
            ->decorate('webhook.transport')
            ->args([service('.inner')])
            ->tag('kernel.reset', ['method' => 'reset'])
            ->tag('kernel.test_state', ['keep' => true])
            ->tag('container.remove_if_missing', ['service' => ['test.service_container', 'profiler']])

        ->set('webhook.test.request_factory', RequestFactory::class)
            ->public()
            ->args([
                abstract_arg('secrets'),
                abstract_arg('signing algorithm'),
                abstract_arg('signature header name'),
                abstract_arg('event header name'),
                abstract_arg('id header name'),
                abstract_arg('timestamp header name'),
                abstract_arg('signature format'),
                service('clock')->nullOnInvalid(),
            ])
            ->tag('container.remove_if_missing', ['service' => 'test.service_container'])
    ;
};
