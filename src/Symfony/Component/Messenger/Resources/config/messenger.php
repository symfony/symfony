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

use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Bridge\AmazonSqs\Transport\AmazonSqsTransportFactory;
use Symfony\Component\Messenger\Bridge\AmpSql\Transport\AmpSqlTransportFactory;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpTransportFactory;
use Symfony\Component\Messenger\Bridge\Beanstalkd\Transport\BeanstalkdTransportFactory;
use Symfony\Component\Messenger\Bridge\MongoDb\Transport\MongoDbTransportFactory;
use Symfony\Component\Messenger\Bridge\Redis\Transport\RedisTransportFactory;
use Symfony\Component\Messenger\EventListener\AddErrorDetailsStampListener;
use Symfony\Component\Messenger\EventListener\DispatchOnFailureListener;
use Symfony\Component\Messenger\EventListener\DispatchPcntlSignalListener;
use Symfony\Component\Messenger\EventListener\ReleaseDeduplicationLockOnFailureListener;
use Symfony\Component\Messenger\EventListener\ResetMemoryUsageListener;
use Symfony\Component\Messenger\EventListener\ResetServicesListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnCustomStopExceptionListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnRestartSignalListener;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\HandledEnvelopeProviderInterface;
use Symfony\Component\Messenger\Handler\RedispatchMessageHandler;
use Symfony\Component\Messenger\Middleware\AddBusNameStampMiddleware;
use Symfony\Component\Messenger\Middleware\AddDefaultStampsMiddleware;
use Symfony\Component\Messenger\Middleware\ChainMiddleware;
use Symfony\Component\Messenger\Middleware\DecodeFailedMessageMiddleware;
use Symfony\Component\Messenger\Middleware\DeduplicateMiddleware;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\DispatchOnFailureMiddleware;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\HistoryMiddleware;
use Symfony\Component\Messenger\Middleware\InboxMiddleware;
use Symfony\Component\Messenger\Middleware\LoggingMiddleware;
use Symfony\Component\Messenger\Middleware\OnBehalfOfMiddleware;
use Symfony\Component\Messenger\Middleware\RejectRedeliveredMessageMiddleware;
use Symfony\Component\Messenger\Middleware\RouterContextMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Middleware\TraceableMiddleware;
use Symfony\Component\Messenger\Middleware\ValidationMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\RoutableMessageBus;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransportFactory;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\IdentityStampHeaderMapper;
use Symfony\Component\Messenger\Transport\Serialization\InteropSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Normalizer\FlattenExceptionNormalizer;
use Symfony\Component\Messenger\Transport\Serialization\Normalizer\MessageStampNormalizer;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\Serialization\SigningSerializer;
use Symfony\Component\Messenger\Transport\Sync\SyncTransportFactory;
use Symfony\Component\Messenger\Transport\TransportFactory;
use Symfony\Component\Messenger\WorkerRestarter;
use Symfony\Component\String\LazyString;
use Symfony\Component\Uid\Uuid;

return static function (ContainerConfigurator $container) {
    $container->services()
        // Asynchronous
        ->set('messenger.senders_locator', SendersLocator::class)
            ->args([
                abstract_arg('per message senders map'),
                abstract_arg('senders service locator'),
            ])
        ->set('messenger.middleware.send_message', SendMessageMiddleware::class)
            ->abstract()
            ->args([
                service('messenger.senders_locator'),
                service('event_dispatcher'),
            ])
            ->call('setLogger', [service('logger')->ignoreOnInvalid()])
            ->tag('monolog.logger', ['channel' => 'messenger'])

        // Message encoding/decoding
        ->set('messenger.transport.symfony_serializer', Serializer::class)
            ->args([
                service('serializer'),
                abstract_arg('format'),
                abstract_arg('context'),
                abstract_arg('message type to serialized type map'),
            ])

        ->set('messenger.transport.interop_serializer', InteropSerializer::class)
            ->args([
                service('messenger.transport.symfony_serializer'),
                null,
                tagged_iterator('messenger.stamp_header_mapper'),
            ])

        ->set('messenger.stamp_header_mapper.identity', IdentityStampHeaderMapper::class)
            ->tag('messenger.stamp_header_mapper')

        ->set('serializer.normalizer.flatten_exception', FlattenExceptionNormalizer::class)
            ->tag('serializer.normalizer', ['built_in' => true, 'priority' => -880])

        ->set('serializer.normalizer.message_stamp', MessageStampNormalizer::class)
            ->tag('serializer.normalizer', ['built_in' => true, 'priority' => -880])

        ->set('.messenger.transport.native_php_serializer', PhpSerializer::class)
        ->set('messenger.transport.native_php_serializer', PhpSerializer::class)
            ->factory('current')
            ->args([[service('.messenger.transport.native_php_serializer')]])
        ->alias('messenger.default_serializer', 'messenger.transport.native_php_serializer')
        ->alias(SerializerInterface::class, 'messenger.default_serializer')

        ->set('messenger.signing_serializer', SigningSerializer::class)
            ->abstract()
            ->args([
                abstract_arg('the serializer of the transport'),
                service('.messenger.signing_serializer.lazy_signing_key'),
                'sha256',
                false, // set by MessengerBundle for the failure transports
            ])
        ->set('.messenger.signing_serializer.message_types', SigningSerializer::class)
            ->abstract()
            ->factory([SigningSerializer::class, 'forMessageTypes'])
            ->args([
                abstract_arg('the serializer of the transport'),
                service('.messenger.signing_serializer.lazy_signing_key'),
                abstract_arg('message types that require a signature'), // set by MessengerPass
                'sha256',
            ])
        // wrap the signing key in a lazy string to prevent a hard dependency on the kernel.secret parameter
        ->set('.messenger.signing_serializer.lazy_signing_key', 'string')
            ->factory(class_exists(LazyString::class) ? [LazyString::class, 'fromCallable'] : 'current')
            ->args([
                class_exists(LazyString::class, false) ? service_closure('.messenger.signing_serializer.signing_key') : [new Parameter('kernel.secret')],
            ])
        ->set('.messenger.signing_serializer.signing_key', 'string')
            ->factory('current')
            ->args([[new Parameter('kernel.secret')]])

        // Middleware
        ->set('messenger.middleware.handle_message', HandleMessageMiddleware::class)
            ->abstract()
            ->args([
                abstract_arg('bus handler resolver'),
                false,
                service('clock')->nullOnInvalid(),
                service('event_dispatcher'),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger'])
            ->call('setLogger', [service('logger')->ignoreOnInvalid()])

        ->set('messenger.middleware.deduplicate_middleware', DeduplicateMiddleware::class)
            ->args([
                service('lock.factory'),
            ])
            ->tag('container.remove_if_missing', ['service' => 'lock.factory'])

        ->set('messenger.middleware.add_default_stamps_middleware', AddDefaultStampsMiddleware::class)

        ->set('messenger.middleware.add_bus_name_stamp_middleware', AddBusNameStampMiddleware::class)
            ->abstract()

        ->set('messenger.message_id_generator', \Closure::class)
            ->factory([\Closure::class, 'fromCallable'])
            ->args([[Uuid::class, 'v7']])

        ->set('messenger.middleware.flow_context', FlowContextMiddleware::class)
            ->args([
                false,
                service('messenger.message_id_generator')->nullOnInvalid(),
            ])

        ->alias(HandledEnvelopeProviderInterface::class, 'messenger.middleware.flow_context')

        ->set('messenger.middleware.on_behalf_of', OnBehalfOfMiddleware::class)
            ->args([
                service('security.untracked_token_storage'),
                service('messenger.middleware.flow_context'),
            ])

        ->set('messenger.middleware.dispatch_after_current_bus', DispatchAfterCurrentBusMiddleware::class)

        ->set('messenger.middleware.inbox', InboxMiddleware::class)
            ->args([
                abstract_arg('inboxes, by transport name'),
                abstract_arg('failure transport names'),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('messenger.middleware.history', HistoryMiddleware::class)
            ->args([
                service('messenger.history.store'),
                service('messenger.default_serializer'),
                abstract_arg('maximum size of the messages that are kept'),
                service('logger')->ignoreOnInvalid(),
                service('clock'),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('messenger.middleware.chain', ChainMiddleware::class)
            ->args([
                service('messenger.routable_message_bus'),
                service('messenger.senders_locator'),
            ])

        ->set('messenger.middleware.dispatch_on_failure', DispatchOnFailureMiddleware::class)
            ->args([
                service('messenger.routable_message_bus'),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('messenger.middleware.validation', ValidationMiddleware::class)
            ->args([
                service('validator'),
            ])

        ->set('messenger.middleware.reject_redelivered_message_middleware', RejectRedeliveredMessageMiddleware::class)

        ->set('messenger.middleware.failed_message_processing_middleware', FailedMessageProcessingMiddleware::class)
            ->args([
                abstract_arg('failure transport names'),
            ])

        ->set('messenger.transport.serializer_locator', ServiceLocator::class)
            ->args([[]])
            ->tag('container.service_locator')

        ->set('messenger.middleware.decode_failed_message_middleware', DecodeFailedMessageMiddleware::class)
            ->args([
                service('messenger.transport.serializer_locator'),
                abstract_arg('failure transport names'),
            ])

        ->set('messenger.middleware.traceable', TraceableMiddleware::class)
            ->abstract()
            ->args([
                service('debug.stopwatch'),
            ])
            ->tag('container.remove_if_missing', ['service' => 'debug.stopwatch'])

        ->set('messenger.middleware.router_context', RouterContextMiddleware::class)
            ->args([
                service('router'),
            ])

        ->set('messenger.middleware.logging', LoggingMiddleware::class)
            ->args([
                service('logger'),
                service('clock'),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger'])

        // Discovery
        ->set('messenger.receiver_locator', ServiceLocator::class)
            ->args([
                [],
            ])
            ->tag('container.service_locator')

        // Transports
        ->set('messenger.transport_factory', TransportFactory::class)
            ->args([
                tagged_iterator('messenger.transport_factory'),
            ])

        ->set('messenger.transport.amqp.factory', AmqpTransportFactory::class)

        ->set('messenger.transport.amp_sql.factory', AmpSqlTransportFactory::class)

        ->set('messenger.transport.redis.factory', RedisTransportFactory::class)

        ->set('messenger.transport.sync.factory', SyncTransportFactory::class)
            ->args([
                service('messenger.routable_message_bus'),
                service('messenger.retry_strategy_locator'),
                abstract_arg('failure transports by transport name'),
                service('event_dispatcher'),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('messenger.transport_factory')
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('messenger.transport.in_memory.factory', InMemoryTransportFactory::class)
            ->args([
                service('clock')->nullOnInvalid(),
            ])
            ->tag('messenger.transport_factory')
            ->tag('kernel.reset', ['method' => 'reset'])

        ->set('messenger.transport.sqs.factory', AmazonSqsTransportFactory::class)
            ->args([
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('messenger.transport.beanstalkd.factory', BeanstalkdTransportFactory::class)

        ->set('messenger.transport.mongodb.factory', MongoDbTransportFactory::class)
            ->args([
                service('clock'),
            ])

        // retry
        ->set('messenger.retry_strategy_locator', ServiceLocator::class)
            ->args([
                [],
            ])
            ->tag('container.service_locator')

        ->set('messenger.retry.abstract_multiplier_retry_strategy', MultiplierRetryStrategy::class)
            ->abstract()
            ->args([
                abstract_arg('max retries'),
                abstract_arg('delay ms'),
                abstract_arg('multiplier'),
                abstract_arg('max delay ms'),
                abstract_arg('jitter'),
            ])

        // cooldown
        ->set('messenger.cooldown_strategy_locator', ServiceLocator::class)
            ->args([[]])
            ->tag('container.service_locator')

        // rate limiter
        ->set('messenger.rate_limiter_locator', ServiceLocator::class)
            ->args([[]])
            ->tag('container.service_locator')

        // worker event listener
        ->set('messenger.retry.send_failed_message_for_retry_listener', SendFailedMessageForRetryListener::class)
            ->args([
                abstract_arg('senders service locator'),
                service('messenger.retry_strategy_locator'),
                service('logger')->ignoreOnInvalid(),
                service('event_dispatcher'),
            ])
            ->tag('kernel.event_subscriber')
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('messenger.failure.add_error_details_stamp_listener', AddErrorDetailsStampListener::class)
            ->tag('kernel.event_subscriber')

        ->set('messenger.failure.release_deduplication_lock_on_failure_listener', ReleaseDeduplicationLockOnFailureListener::class)
            ->args([
                service('lock.factory'),
            ])
            ->tag('kernel.event_subscriber')
            ->tag('container.remove_if_missing', ['service' => 'lock.factory'])

        ->set('messenger.failure.send_failed_message_to_failure_transport_listener', SendFailedMessageToFailureTransportListener::class)
            ->args([
                abstract_arg('failure transports'),
                service('logger')->ignoreOnInvalid(),
                abstract_arg('failure transports by name'),
            ])
            ->tag('kernel.event_subscriber')
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('messenger.failure.dispatch_on_failure_listener', DispatchOnFailureListener::class)
            ->args([
                service('messenger.routable_message_bus'),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('kernel.event_subscriber')
            ->tag('monolog.logger', ['channel' => 'messenger'])

        ->set('messenger.listener.dispatch_pcntl_signal_listener', DispatchPcntlSignalListener::class)
            ->tag('kernel.event_subscriber')

        ->set('cache.messenger.restart_workers_signal')
            ->parent('cache.app')
            ->private()
            ->tag('cache.pool')
            ->tag('container.remove_if_missing', ['service' => 'cache.app'])

        ->set('messenger.worker_restarter', WorkerRestarter::class)
            ->args([
                service('cache.messenger.restart_workers_signal'),
            ])
            ->tag('container.remove_if_missing', ['service' => 'cache.messenger.restart_workers_signal'])
        ->alias(WorkerRestarter::class, 'messenger.worker_restarter')

        ->set('messenger.listener.stop_worker_on_restart_signal_listener', StopWorkerOnRestartSignalListener::class)
            ->args([
                service('cache.messenger.restart_workers_signal'),
                service('logger')->ignoreOnInvalid(),
            ])
            ->tag('kernel.event_subscriber')
            ->tag('monolog.logger', ['channel' => 'messenger'])
            ->tag('container.remove_if_missing', ['service' => 'cache.messenger.restart_workers_signal'])

        ->set('messenger.listener.stop_worker_on_stop_exception_listener', StopWorkerOnCustomStopExceptionListener::class)
            ->tag('kernel.event_subscriber')

        ->set('messenger.listener.reset_services', ResetServicesListener::class)
            ->args([
                service('services_resetter'),
            ])
            ->tag('container.remove_if_missing', ['service' => 'console.command.messenger_consume_messages'])

        ->set('messenger.listener.reset_memory_usage', ResetMemoryUsageListener::class)
            ->tag('kernel.event_subscriber')

        ->set('messenger.routable_message_bus', RoutableMessageBus::class)
            ->public()
            ->args([
                abstract_arg('message bus locator'),
                service('messenger.default_bus'),
            ])

        ->set('messenger.redispatch_message_handler', RedispatchMessageHandler::class)
            ->args([
                service('messenger.default_bus'),
            ])
            ->tag('messenger.message_handler', ['sign' => true])

        ->set('messenger.failed_message_repository', FailedMessageRepository::class)
            ->args([
                abstract_arg('Failure transports'),
                abstract_arg('Default failure transport name'),
                service('.messenger.transport.native_php_serializer')->nullOnInvalid(),
                service('messenger.routable_message_bus'),
            ])

        ->alias(FailedMessageRepository::class, 'messenger.failed_message_repository')
    ;
};
