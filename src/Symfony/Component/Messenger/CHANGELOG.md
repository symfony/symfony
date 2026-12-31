CHANGELOG
=========

8.3
---

 * Add `--format=json` to `debug:messenger`
 * Add `ReleasableReceiverInterface` to let the worker give back to the transport the messages it fetched but did not start handling when it stops
 * Stop the worker gracefully on Ctrl+C and Ctrl+Break on Windows in `messenger:consume` and `messenger:failed:retry`
 * Add the `consumable` option of transports to leave a transport that another application consumes out of `messenger:consume`
 * Add an `$offset` argument to `FailedMessageRepository::all()`
 * Add `--max` to `messenger:failed:retry` to limit the number of matching messages selected for retry
 * Add `--exception-filter` to `messenger:failed:show`, `messenger:failed:retry` and `messenger:failed:remove`
 * Add `QueueStatsAwareInterface` to let `messenger:stats` show the age of the oldest ready message and the number of delayed messages
 * Add `ReleasableReceiverInterface` to let the worker give back to the transport the messages it fetched but did not start handling when it stops
 * Add the `consumable` option of transports to leave a transport that another application consumes out of `messenger:consume`
 * Add `--group-by=exception` to `messenger:failed:show --stats` to count messages by their last exception class
 * Add `OnBehalfOfStamp`, `OnBehalfOfMiddleware` and the `on_behalf_of_stamp` option to attribute messages to the user who caused them to be dispatched
 * Add `HandledEnvelopeProviderInterface`, implemented by `FlowContextMiddleware`, to read the envelope of the message being handled

8.2
---

 * Resolve env vars at compile time in bundle options used to build the container
 * Pass serializable router context parameters, including `_locale`, to async Messenger handlers using `RouterContextMiddleware`
 * Add `#[AsMessageMiddleware]` and the `messenger.middleware` tag to add a middleware to a bus, placed with `before` and `after`
 * Add `before` and `after` to `#[AsMessageHandler]` and the `messenger.message_handler` tag to order handlers
 * [BC BREAK] Make `AsMessageHandler::$priority` nullable, defaulting to `null`
 * Add the `messages` option of buses and the `$messageTypes` argument of `MessageBus`, to restrict the types of the messages the application can dispatch on a bus
 * Add the `unwrap_exceptions` option of buses and the `$unwrapExceptions` argument of `MessageBus`, to throw the exception of the failing handler instead of `HandlerFailedException` when the application dispatches a message
 * Add `InteropSerializer`, the `messenger.transport.interop_serializer` service, and `StampHeaderMapperInterface`, `IdentityStampHeaderMapper` and the `messenger.stamp_header_mapper` tag to exchange messages and their stamps with other applications
 * Add `RedispatchStamp` to make a worker send a received message to its senders instead of handling it
 * Deprecate `RedispatchMessageHandler`, dispatch the message wrapped in the `RedispatchMessage` with a `TransportNamesStamp` instead
 * Add the listeners of a `messenger:consume` or `messenger:failed:retry` run to a `ScopedEventDispatcher` instead of to the event dispatcher of the application
 * Add `FailedMessageRepository` and `FailedMessageFilter` to list, inspect, remove and redispatch failed messages outside the console
 * Add `MessengerBundle`, which provides the `messenger` configuration and the services previously provided by `FrameworkBundle` under `framework.messenger`
 * Add `ClaimCheckSerializer` and the `claim_check` transport option to offload the bodies of large messages to a PSR-6 cache pool
 * Add routing and failure transport information and the `--message` and `--middleware` options to the `debug:messenger` command
 * Add `HandlerStartingEvent`, `HandlerSuccessEvent` and `HandlerFailureEvent`, dispatched around each handler call
 * Add `$serializedTypeNameAliases` parameter to `#[AsMessage]` to accept alternate serialized type names when decoding
 * Add `--failed-after` and `--failed-before` options to the `messenger:failed:retry`, `messenger:failed:remove` and `messenger:failed:show` commands, and a `--class-filter` option to `messenger:failed:retry`
 * Add a `$clock` argument to `FailedMessagesRetryCommand`, `FailedMessagesShowCommand` and `FailedMessagesRemoveCommand`
 * Make `RedispatchMessage` dispatch to the senders configured for the message when `$transportNames` is empty, instead of to no sender at all
 * Add `MessageExecutionStrategyFactoryInterface` and the `messenger.execution_strategy_factory` option to make the `messenger:consume` command run its messages with a custom `MessageExecutionStrategyInterface`
 * Add `InFlightMessageCountAwareInterface` and `Worker::getInFlightMessageCount()`, make `ResetServicesListener` wait until no message is in flight to reset the services, and add `WorkerMessagesCompletedEvent`, dispatched when such a strategy completes messages started earlier
 * Add `AckAwareDispatcher` to let the execution strategies dispatch a message and handle the acks of its batch handlers like the sync strategy does, including when messages are dispatched concurrently in different fibers
 * Add a `--concurrency` option to the `messenger:consume` command to process messages in parallel
 * Add a `--redispatch` option to the `messenger:failed:retry` command to send messages back to their transport instead of handling them in the command
 * Add the `priority` option of transports to order the receivers `messenger:consume --all` consumes
 * Add an optional `extra` key to the encoded envelope passed to `SerializerInterface::decode()`, holding metadata added by the receiving transport
 * Add `LoggingMiddleware` to log the processing time and memory usage of each message
 * Add the `messenger:show` command to list and inspect pending messages of a transport
 * Make the `messenger:consume` and `messenger:failed:retry` commands exit immediately when a second `SIGINT` is received
 * Add a `transport` option to `#[AsMessageHandler]` and to the `messenger.message_handler` tag to route the handled messages to that transport and bind the handler to it
 * Add `OutboxStamp`, `OutboxSender` and the `outbox` option of transports to store messages in an outbox transport and forward them to their target transport when the outbox is consumed
 * Add `StopWorkerOnIdleListener` to stop the worker as soon as no message is available
 * Make `InMemoryTransport` implement `ListableReceiverInterface` and `MessageCountAwareInterface`
 * Add the `retry` and `failure_transport` options to the `sync://` transport, and `SyncMessageFailedEvent` and `SyncMessageRetryingEvent`, dispatched by that transport
 * Add the `$retryStrategy`, `$failureSender`, `$eventDispatcher` and `$logger` arguments to `SyncTransport`, and the `$retryStrategyLocator`, `$failureSenderLocator`, `$eventDispatcher` and `$logger` arguments to `SyncTransportFactory`
 * Add the `messenger.serializer.symfony_serializer.service` option
 * Add the `messenger.reject_redelivered_messages` option to allow disabling `RejectRedeliveredMessageMiddleware`
 * Add `PropagatedStampInterface` and `FlowContextMiddleware` to copy stamps onto the messages dispatched while handling the message carrying them
 * Allow handler methods to declare `Envelope` or stamp-typed arguments after the message
 * Add `CorrelationStamp`, `MessageIdStamp` and `CausationStamp`, added by `FlowContextMiddleware` when the `messenger.identity_stamps` option is enabled
 * Add the `sign` option of transports and the `$acceptUnverified` argument of `SigningSerializer` to sign every message of a transport
 * Deprecate passing a list of message types to `SigningSerializer`, pass the algorithm instead to sign every message
 * Deprecate signing only the messages whose handlers have the `sign` option, set the `sign` option of their transports instead
 * Deprecate `MessageTypeAwareSerializerInterface` and the `getMessageType()` method of `PhpSerializer` and `Serializer`
 * Make `SigningSerializer` sign the messages it did not verify as unverified, and refuse such a message when its type requires a signature
 * Make `SigningSerializer` sign every header written by the serializer it decorates, except `Content-Type`, and pass only the signed headers to that serializer
 * Add `TrustStamp`, for transports that yield messages created in the same process to have `SigningSerializer` sign them as verified and `SendMessageMiddleware` honor their `RedispatchStamp`
 * Add argument `$timeout` to `MessageExecutionStrategyInterface::wait()`
 * Make `HandleMessageMiddleware` refuse to call the handlers that require a signature for an envelope marked untrusted
 * Sign messages with a serializer created for each transport instead of decorating the serializer services: encoding with `messenger.default_serializer` or another serializer service does not sign anymore
 * Add `ChainStamp` and `ChainMiddleware` to dispatch messages one after another, with `MessageStampNormalizer` to carry the messages held by stamps with the Symfony serializer
 * Add `chain` to the default bus middleware, between `send_message` and `handle_message`
 * Add `DispatchOnFailureStamp`, `FailedMessageStamp`, `DispatchOnFailureMiddleware` and `DispatchOnFailureListener` to dispatch a message when another one fails for good
 * Add `dispatch_on_failure` to the default bus middleware, between `flow_context` and `dispatch_after_current_bus`
 * Accept a list of keys in `SigningSerializer::__construct()` to rotate them
 * Add the `messenger.serializer.signing_secret` option
 * Add `BatchDispatcher` to dispatch several messages and send them to their transports in batches
 * Add `BatchSenderInterface` for the senders that send several messages at once, and `BatchSendFailedException` to tell which messages of a batch were sent
 * Add an optional `receivers` argument to the `messenger:stop-workers` command to stop only the workers that consume these transports
 * Add the invokable `WorkerRestarter` service to stop the workers of some or all transports from code
 * Add the `messenger.deduplication.lock_factory` option to take the deduplication locks from another lock factory than `lock.factory`
 * Add `SenderStampInterface` for the non-sendable stamps that an outbox keeps for the sender of the messages it forwards
 * Add a `--stop-when-empty` option to the `messenger:consume` command and a `stop_when_empty` option to `Worker::run()` to handle the pending messages and exit instead of waiting for new ones
 * Add `InboxInterface`, `InboxMiddleware` and the `inbox` option of transports to skip the handlers of the messages that the inbox of their transport recorded already
 * Add the `cooldown_strategy` option of transports, `CooldownStrategyInterface`, `CooldownStatus`, `MultiplierCooldownStrategy` and `WorkerTransportCoolingDownEvent` to stop consuming a transport for a while after messages received from it fail or fetching from it fails
 * Add the `$cooldownStrategies` argument to `Worker` and the `$cooldownStrategyLocator` argument to `ConsumeMessagesCommand`
 * Log the names of the consumed transports when a worker starts
 * Display the stamps of failed messages with `-vv` in the `messenger:failed:show`, `messenger:failed:retry` and `messenger:failed:remove` commands
 * Close the transports that implement `CloseableTransportInterface` when the kernel shuts down
 * Add the `$deferFlush` argument and the `deferFlush()` method to `AckStamp` and `Acknowledger`, to flush a full batch in a dispatch of its own
 * Make `BatchHandlerTrait` leave a full batch to the worker, which flushes it in a dispatch of its own right after the dispatch of the message that filled it

8.1
---

 * Add `forceRetry()` method to `RecoverableExceptionInterface`
 * Add `DecodeFailedMessageMiddleware` to re-decode failed messages using the transport's serializer
 * Receivers no longer delete messages on decode failure; they are routed through the normal retry/failure transport path
 * Add regex support for transport name patterns in the `messenger:consume` command
 * Add an idle timeout option to the `BatchHandlerTrait`
 * Add argument `$fetchSize` to `ReceiverInterface::get()` and `QueueReceiverInterface::getFromQueues()`, and to all bridges
 * Add a `--fetch-size` option to the `messenger:consume` command to control how many messages are fetched per iteration
 * Add `MessageExecutionStrategyInterface` and `SyncMessageExecutionStrategy` to decouple message execution from the `Worker`
 * Allow configuring the service reset interval in the `messenger:consume` command via the `--no-reset` option
 * Add `AmqpPriorityStamp` to set per-message priority on the AMQP transport
 * Add `ReleaseDeduplicationLockOnFailureListener` that releases the deduplication lock when a message fails and will not be retried
 * Deprecate `StopWorkerOnTimeLimitListener` in favor of the `time_limit` worker option

8.0
---

 * Remove `text` format when using the `messenger:stats` command; use `txt` instead
 * Add method `getRetryDelay()` to `RecoverableExceptionInterface`

7.4
---

 * Add `--exclude-receivers` option to the `messenger:consume command`
 * Allow any `ServiceResetterInterface` implementation in `ResetServicesListener`
 * Add `Symfony\Component\Messenger\Middleware\AddDefaultStampsMiddleware` and `Symfony\Component\Messenger\Message\DefaultStampsProviderInterface`
 * Add the possibility to configure exchange to exchange bindings in AMQP transport
 * Add `MessageSentToTransportsEvent` that is dispatched only after the message was sent to at least one transport
 * Support signing messages per handler

7.3
---

 * Add `CloseableTransportInterface` to allow closing the transport
 * Add `SentForRetryStamp` that identifies whether a failed message was sent for retry
 * Add `Symfony\Component\Messenger\Middleware\DeduplicateMiddleware` and `Symfony\Component\Messenger\Stamp\DeduplicateStamp`
 * Add `--class-filter` option to the `messenger:failed:remove` command
 * Add `$stamps` parameter to `HandleTrait::handle`
 * Add `Symfony\Component\Messenger\EventListener\ResetMemoryUsageListener` to reset PHP's peak memory usage for each processed message

7.2
---

 * Add `$previous` to the exception output at the `messenger:failed:show` command
 * `WrappedExceptionsInterface` now extends PHP's `Throwable` interface
 * Add `#[AsMessage]` attribute with `$transport` parameter for message routing
 * Add `--format` option to the `messenger:stats` command
 * Add `getRetryDelay()` method to `RecoverableExceptionInterface`
 * Add `skip` option to `messenger:failed:retry` command when run interactively to skip message and requeue it
 * Add the ability to asynchronously notify transports about which messages are still being processed by the worker, using `pcntl_alarm()`

7.1
---

 * `InMemoryTransportFactory` creates the `InMemoryTransport` with a clock (if configured in the factory)
 * Add option `redis_sentinel` as an alias for `sentinel_master`
 * Add `--all` option to the `messenger:consume` command
 * Add parameter `$jitter` to `MultiplierRetryStrategy` in order to randomize delay and prevent the thundering herd effect
 * Add `SIGQUIT` signal among list of signals that gracefully shut down `messenger:consume` and `messenger:failed:retry` commands
 * Add `EnvelopeAwareExceptionInterface` for exceptions thrown from middlewares to prevent stamps added by previous middlewares being dropped

7.0
---

 * Add parameter `$isSameDatabase` to `DoctrineTransport::configureSchema()`
 * Remove `MessageHandlerInterface` and `MessageSubscriberInterface`, use `#[AsMessageHandler]` instead
 * Remove `StopWorkerOnSigtermSignalListener` in favor of using the `SignalableCommandInterface`
 * Remove `StopWorkerOnSignalsListener` in favor of using the `SignalableCommandInterface`
 * Remove `Symfony\Component\Messenger\Transport\InMemoryTransport` and
   `Symfony\Component\Messenger\Transport\InMemoryTransportFactory` in favor of
   `Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport` and
   `Symfony\Component\Messenger\Transport\InMemory\InMemoryTransportFactory`
 * Remove `HandlerFailedException::getNestedExceptions()`, `HandlerFailedException::getNestedExceptionsOfClass()`
   and `DelayedMessageHandlingException::getExceptions()` which are replaced by a new `getWrappedExceptions()` method

6.4
---

 * Deprecate `StopWorkerOnSignalsListener` in favor of using the `SignalableCommandInterface`
 * Add `HandlerDescriptor::getOptions`
 * Add support for multiple Redis Sentinel hosts
 * Add `--all` option to the `messenger:failed:remove` command
 * Add `WrappedExceptionsInterface` interface for exceptions that hold multiple individual exceptions
 * Deprecate `HandlerFailedException::getNestedExceptions()`, `HandlerFailedException::getNestedExceptionsOfClass()`
   and `DelayedMessageHandlingException::getExceptions()` which are replaced by a new `getWrappedExceptions()` method

6.3
---

 * Add support for namespace wildcards in the HandlersLocator to allow routing multiple messages within the same namespace
 * Deprecate `Symfony\Component\Messenger\Transport\InMemoryTransport` and
   `Symfony\Component\Messenger\Transport\InMemoryTransportFactory` in favor of
   `Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport` and
   `Symfony\Component\Messenger\Transport\InMemory\InMemoryTransportFactory`
 * Allow passing a string instead of an array in `TransportNamesStamp`
 * Allow to define batch size when using `BatchHandlerTrait` with `getBatchSize()`
 * Deprecate `StopWorkerOnSigtermSignalListener` in favor of
   `StopWorkerOnSignalsListener` and make it configurable with SIGINT and
   SIGTERM by default
 * Add `RedispatchMessage` and `RedispatchMessageHandler`
 * Add optional parameter `$isSameDatabase` to `DoctrineTransport::configureSchema()`

6.2
---

 * Add new `messenger:stats` command that returns a list of transports with their "to be processed" message count
 * Add `TransportNamesStamp` to change the transport while dispatching a message
 * Add support for rate limited transports by using the RateLimiter component.
 * Deprecate `MessageHandlerInterface` and `MessageSubscriberInterface`, use `#[AsMessageHandler]` instead
 * Add new parameter `allowNoSenders` to `SendMessageMiddleware` to enable throwing when a message doesn't have a sender

6.1
---

 * Add `SerializedMessageStamp` to avoid serializing a message when a retry occurs
 * Automatically resolve handled message type when method different from `__invoke` is used as handler
 * Allow `#[AsMessageHandler]` attribute on methods

6.0
---

 * Remove deprecated classes `Symfony/Component/Messenger/Transport/AmqpExt`, `Symfony/Component/Messenger/Transport/Doctrine` and `Symfony/Component/Messenger/Transport/Redis`.
 * Class `MessengerPass` cannot be configured with constructor arguments
 * Remove constructor arguments and getters for `RedeliveryStamp`'s properties `exceptionMessage` and `flattenException`

5.4
---

 * Add `AsMessageHandler` attribute for declaring message handlers on PHP 8.
 * Add support for handling messages in batches with `BatchHandlerInterface` and corresponding trait
 * Add `StopWorkerExceptionInterface` and its implementation `StopWorkerException` to stop the worker.
 * Add support for resetting container services after each messenger message.
 * Added `WorkerMetadata` class which allows you to access the configuration details of a worker, like `queueNames` and `transportNames` it consumes from.
 * New method `getMetadata()` was added to `Worker` class which returns the `WorkerMetadata` object.
 * Deprecate not setting the `reset_on_message` config option, its default value will change to `true` in 6.0
 * Add log when worker should stop.
 * Add log when `SIGTERM` is received.
 * Add `--stats` and `--class-filter` options to `FailedMessagesShowCommand`

5.3
---

 * Add the `RouterContextMiddleware` to restore the original router context when handling a message
 * `InMemoryTransport` can perform message serialization through dsn `in-memory://?serialize=true`.
 * Added `queues` option to `Worker` to only fetch messages from a specific queue from a receiver implementing `QueueReceiverInterface`.

5.2.0
-----

 * The `RedeliveryStamp` will no longer be populated with error data. This information is now stored in the `ErrorDetailsStamp` instead.
 * Added `FlattenExceptionNormalizer` to give more information about the exception on Messenger background processes. The `FlattenExceptionNormalizer` has a higher priority than `ProblemNormalizer` and it is only used when the Messenger serialization context is set.
 * Added factory methods `DelayStamp::delayFor(\DateInterval)` and `DelayStamp::delayUntil(\DateTimeInterface)`.
 * Removed the exception when dispatching a message with a `DispatchAfterCurrentBusStamp` and not in a context of another dispatch call
 * Added `WorkerMessageRetriedEvent`

5.1.0
-----

 * Moved AmqpExt transport to package `symfony/amqp-messenger`. All classes in `Symfony\Component\Messenger\Transport\AmqpExt` have been moved to `Symfony\Component\Messenger\Bridge\Amqp\Transport`
 * Moved Doctrine transport to package `symfony/doctrine-messenger`. All classes in `Symfony\Component\Messenger\Transport\Doctrine` have been moved to `Symfony\Component\Messenger\Bridge\Doctrine\Transport`
 * Moved RedisExt transport to package `symfony/redis-messenger`. All classes in `Symfony\Component\Messenger\Transport\RedisExt` have been moved to `Symfony\Component\Messenger\Bridge\Redis\Transport`
 * Added support for passing a `\Throwable` argument to `RetryStrategyInterface` methods. This allows to define strategies based on the reason of the handling failure.
 * Added `StopWorkerOnFailureLimitListener` to stop the worker after a specified amount of failed messages is reached.
 * Added `RecoverableExceptionInterface` interface to force retry.

5.0.0
-----

 * The `LoggingMiddleware` class has been removed, pass a logger to `SendMessageMiddleware` instead.
 * made `SendersLocator` require a `ContainerInterface` as 2nd argument

4.4.0
-----

 * Added support for auto trimming of Redis streams.
 * `InMemoryTransport` handle acknowledged and rejected messages.
 * Made all dispatched worker event classes final.
 * Added support for `from_transport` attribute on `messenger.message_handler` tag.
 * Added support for passing `dbindex` as a query parameter to the redis transport DSN.
 * Added `WorkerStartedEvent` and `WorkerRunningEvent`
 * [BC BREAK] Removed `SendersLocatorInterface::getSenderByAlias` added in 4.3.
 * [BC BREAK] Removed `$retryStrategies` argument from `Worker::__construct`.
 * [BC BREAK] Changed arguments of `ConsumeMessagesCommand::__construct`.
 * [BC BREAK] Removed `$senderClassOrAlias` argument from `RedeliveryStamp::__construct`.
 * [BC BREAK] Removed `UnknownSenderException`.
 * [BC BREAK] Removed `WorkerInterface`.
 * [BC BREAK] Removed `$onHandledCallback` of `Worker::run(array $options = [], callable $onHandledCallback = null)`.
 * [BC BREAK] Removed `StopWhenMemoryUsageIsExceededWorker` in favor of `StopWorkerOnMemoryLimitListener`.
 * [BC BREAK] Removed `StopWhenMessageCountIsExceededWorker` in favor of `StopWorkerOnMessageLimitListener`.
 * [BC BREAK] Removed `StopWhenTimeLimitIsReachedWorker` in favor of `StopWorkerOnTimeLimitListener`.
 * [BC BREAK] Removed `StopWhenRestartSignalIsReceived` in favor of `StopWorkerOnRestartSignalListener`.
 * The component is not marked as `@experimental` anymore.
 * Marked the `MessengerDataCollector` class as `@final`.
 * Added support for `DelayStamp` to the `redis` transport.

4.3.0
-----

 * Added `NonSendableStampInterface` that a stamp can implement if
   it should not be sent to a transport. Transport serializers
   must now check for these stamps and not encode them.
 * [BC BREAK] `SendersLocatorInterface` has an additional method:
   `getSenderByAlias()`.
 * Removed argument `?bool &$handle = false` from `SendersLocatorInterface::getSenders`
 * A new `ListableReceiverInterface` was added, which a receiver
   can implement (when applicable) to enable listing and fetching
   individual messages by id (used in the new "Failed Messages" commands).
 * Both `SenderInterface::send()` and `ReceiverInterface::get()`
   should now (when applicable) add a `TransportMessageIdStamp`.
 * Added `WorkerStoppedEvent` dispatched when a worker is stopped.
 * Added optional `MessageCountAwareInterface` that receivers can implement
   to give information about how many messages are waiting to be processed.
 * [BC BREAK] The `Envelope::__construct()` signature changed:
   you can no longer pass an unlimited number of stamps as the second,
   third, fourth, arguments etc: stamps are now an array passed to the
   second argument.
 * [BC BREAK] The `MessageBusInterface::dispatch()` signature changed:
   a second argument `array $stamps = []` was added.
 * Added new `messenger:stop-workers` command that sends a signal
   to stop all `messenger:consume` workers.
 * [BC BREAK] The `TransportFactoryInterface::createTransport()` signature
   changed: a required 3rd `SerializerInterface` argument was added.
 * Added a new `SyncTransport` to explicitly handle messages synchronously.
 * Added `AmqpStamp` allowing to provide a routing key, flags and attributes on message publishing.
 * [BC BREAK] Removed publishing with a `routing_key` option from queue configuration, for
   AMQP. Use exchange `default_publish_routing_key` or `AmqpStamp` instead.
 * [BC BREAK] Changed the `queue` option in the AMQP transport DSN to be `queues[name]`. You can
   therefore name the queue but also configure `binding_keys`, `flags` and `arguments`.
 * [BC BREAK] The methods `get`, `ack`, `nack` and `queue` of the AMQP `Connection`
   have a new argument: the queue name.
 * Added optional parameter `prefetch_count` in connection configuration,
   to setup channel prefetch count.
 * New classes: `RoutableMessageBus`, `AddBusNameStampMiddleware`
   and `BusNameStamp` were added, which allow you to add a bus identifier
   to the `Envelope` then find the correct bus when receiving from
   the transport. See `ConsumeMessagesCommand`.
 * The optional `$busNames` constructor argument of the class `ConsumeMessagesCommand` was removed.
 * [BC BREAK] 3 new methods were added to `ReceiverInterface`:
   `ack()`, `reject()` and `get()`. The methods `receive()`
   and `stop()` were removed.
 * [BC BREAK] Error handling was moved from the receivers into
   `Worker`. Implementations of `ReceiverInterface::handle()`
   should now allow all exceptions to be thrown, except for transport
   exceptions. They should also not retry (e.g. if there's a queue,
   remove from the queue) if there is a problem decoding the message.
 * [BC BREAK] `RejectMessageExceptionInterface` was removed and replaced
   by `Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException`,
   which has the same behavior: a message will not be retried
 * The default command name for `ConsumeMessagesCommand` was
   changed from `messenger:consume-messages` to `messenger:consume`
 * `ConsumeMessagesCommand` has two new optional constructor arguments
 * [BC BREAK] The first argument to Worker changed from a single
   `ReceiverInterface` to an array of `ReceiverInterface`.
 * `Worker` has 3 new optional constructor arguments.
 * The `Worker` class now handles calling `pcntl_signal_dispatch()` the
   receiver no longer needs to call this.
 * The `AmqpSender` will now retry messages using a dead-letter exchange
   and delayed queues, instead of retrying via `nack()`
 * Senders now receive the `Envelope` with the `SentStamp` on it. Previously,
   the `Envelope` was passed to the sender and *then* the `SentStamp`
   was added.
 * `SerializerInterface` implementations should now throw a
   `Symfony\Component\Messenger\Exception\MessageDecodingFailedException`
   if `decode()` fails for any reason.
 * [BC BREAK] The default `Serializer` will now throw a
   `MessageDecodingFailedException` if `decode()` fails, instead
   of the underlying exceptions from the Serializer component.
 * Added `PhpSerializer` which uses PHP's native `serialize()` and
   `unserialize()` to serialize messages to a transport
 * [BC BREAK] If no serializer were passed, the default serializer
   changed from `Serializer` to `PhpSerializer` inside `AmqpReceiver`,
   `AmqpSender`, `AmqpTransport` and `AmqpTransportFactory`.
 * Added `TransportException` to mark an exception transport-related
 * [BC BREAK] If listening to exceptions while using `AmqpSender` or `AmqpReceiver`, `\AMQPException` is
   no longer thrown in favor of `TransportException`.
 * Deprecated `LoggingMiddleware`, pass a logger to `SendMessageMiddleware` instead.
 * [BC BREAK] `Connection::__construct()` and `Connection::fromDsn()`
   both no longer have `$isDebug` arguments.
 * [BC BREAK] The Amqp Transport now automatically sets up the exchanges
   and queues by default. Previously, this was done when in "debug" mode
   only. Pass the `auto_setup` connection option to control this.
 * Added a `SetupTransportsCommand` command to setup the transports
 * Added a Doctrine transport. For example, use the `doctrine://default` DSN (this uses the `default` Doctrine entity manager)
 * [BC BREAK] The `getConnectionConfiguration` method on Amqp's `Connection` has been removed.
 * [BC BREAK] A `HandlerFailedException` exception will be thrown if one or more handler fails.
 * [BC BREAK] The `HandlersLocationInterface::getHandlers` method needs to return `HandlerDescriptor`
   instances instead of callables.
 * [BC BREAK] The `HandledStamp` stamp has changed: `handlerAlias` has been renamed to `handlerName`,
   `getCallableName` has been removed and its constructor only has 2 arguments now.
 * [BC BREAK] The `ReceivedStamp` needs to exposes the name of the transport from which the message
   has been received.

4.2.0
-----

 * Added `HandleTrait` leveraging a message bus instance to return a single
   synchronous message handling result
 * Added `HandledStamp` & `SentStamp` stamps
 * All the changes below are BC BREAKS
 * Senders and handlers subscribing to parent interfaces now receive *all* matching messages, wildcard included
 * `MessageBusInterface::dispatch()`, `MiddlewareInterface::handle()` and `SenderInterface::send()` return `Envelope`
 * `MiddlewareInterface::handle()` now require an `Envelope` as first argument and a `StackInterface` as second
 * `EnvelopeAwareInterface` has been removed
 * The signature of `Amqp*` classes changed to take a `Connection` as a first argument and an optional
   `Serializer` as a second argument.
 * `MessageSubscriberInterface::getHandledMessages()` return value has changed. The value of an array item
   needs to be an associative array or the method name.
 * `StampInterface` replaces `EnvelopeItemInterface` and doesn't extend `Serializable` anymore
 * The `ConsumeMessagesCommand` class now takes an instance of `Psr\Container\ContainerInterface`
   as first constructor argument
 * The `EncoderInterface` and `DecoderInterface` have been replaced by a unified `Symfony\Component\Messenger\Transport\Serialization\SerializerInterface`.
 * Renamed `EnvelopeItemInterface` to `StampInterface`
 * `Envelope`'s constructor and `with()` method now accept `StampInterface` objects as variadic parameters
 * Renamed and moved `ReceivedMessage`, `ValidationConfiguration` and `SerializerConfiguration` in the `Stamp` namespace
 * Removed the `WrapIntoReceivedMessage` class
 * `MessengerDataCollector::getMessages()` returns an iterable, not just an array anymore
 * `HandlerLocatorInterface::resolve()` has been removed, use `HandlersLocator::getHandlers()` instead
 * `SenderLocatorInterface::getSenderForMessage()` has been removed, use `SendersLocator::getSenders()` instead
 * Classes in the `Middleware\Enhancers` sub-namespace have been moved to the `Middleware` one
 * Classes in the `Asynchronous\Routing` sub-namespace have been moved to the `Transport\Sender\Locator` sub-namespace
 * The `Asynchronous/Middleware/SendMessageMiddleware` class has been moved to the `Middleware` namespace
 * `SenderInterface` has been moved to the `Transport\Sender` sub-namespace
 * The `ChainHandler` and `ChainSender` classes have been removed
 * `ReceiverInterface` and its implementations have been moved to the `Transport\Receiver` sub-namespace
 * `ActivationMiddlewareDecorator` has been renamed `ActivationMiddleware`
 * `AllowNoHandlerMiddleware` has been removed in favor of a new constructor argument on `HandleMessageMiddleware`
 * The `ContainerHandlerLocator`, `AbstractHandlerLocator`, `SenderLocator` and `AbstractSenderLocator` classes have been removed
 * `Envelope::all()` takes a new optional `$stampFqcn` argument and returns the stamps for the specified FQCN, or all stamps by their class name
 * `Envelope::get()` has been renamed `Envelope::last()`

4.1.0
-----

 * Introduced the component as experimental
