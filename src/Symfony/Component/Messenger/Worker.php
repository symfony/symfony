<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger;

use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Cooldown\CooldownStatus;
use Symfony\Component\Messenger\Cooldown\CooldownStrategyInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRateLimitedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Event\WorkerTransportCoolingDownEvent;
use Symfony\Component\Messenger\Exception\DelayedMessageHandlingException;
use Symfony\Component\Messenger\Exception\EnvelopeAwareExceptionInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\RejectRedeliveredMessageException;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\Execution\DeferredBatchMessageQueue;
use Symfony\Component\Messenger\Execution\MessageExecutionCallback;
use Symfony\Component\Messenger\Execution\MessageExecutionStrategyInterface;
use Symfony\Component\Messenger\Execution\SyncMessageExecutionStrategy;
use Symfony\Component\Messenger\Stamp\AckStamp;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\BatchAcknowledgingReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ConnectionKeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\KeepaliveReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\QueueReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\ReleasableReceiverInterface;
use Symfony\Component\RateLimiter\LimiterInterface;

/**
 * @author Samuel Roze <samuel.roze@gmail.com>
 * @author Tobias Schultze <http://tobion.de>
 *
 * @final
 */
class Worker
{
    private bool $shouldStop = false;
    private WorkerMetadata $metadata;
    private array $acks = [];
    private ?DeferredBatchMessageQueue $unacks = null;
    /**
     * @var \SplObjectStorage<object, array{0: string, 1: Envelope}>
     */
    private \SplObjectStorage $keepalives;
    private \WeakMap $batchReceipts;
    private readonly MessageExecutionCallback $completionCallback;
    /**
     * @var array<string, CooldownStatus> The statuses of the transports the worker skips because they are cooling down or paused
     */
    private array $coolingDownTransports = [];
    /**
     * @var array<string, true> The transports whose pause was logged, until their consumption starts again
     */
    private array $pausedTransports = [];

    private readonly MessageExecutionStrategyInterface $messageExecutionStrategy;

    /**
     * @param ReceiverInterface[]         $receivers          Where the key is the transport name
     * @param CooldownStrategyInterface[] $cooldownStrategies Where the key is the transport name
     */
    public function __construct(
        private array $receivers,
        private MessageBusInterface $bus,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?LoggerInterface $logger = null,
        private ?array $rateLimiters = null,
        private ClockInterface $clock = new Clock(),
        ?MessageExecutionStrategyInterface $messageExecutionStrategy = null,
        private array $cooldownStrategies = [],
        private ?TransportPauser $transportPauser = null,
    ) {
        $this->metadata = new WorkerMetadata([
            'transportNames' => array_keys($receivers),
        ]);
        $this->keepalives = new \SplObjectStorage();
        $this->batchReceipts = new \WeakMap();
        $this->completionCallback = new MessageExecutionCallback($this->preAck(...), $this->enqueueAck(...));
        $this->messageExecutionStrategy = $messageExecutionStrategy ?? new SyncMessageExecutionStrategy($this->bus, $this->enqueueAck(...));
    }

    /**
     * Receive the messages and dispatch them to the bus.
     *
     * Valid options are:
     *  * sleep (default: 1000000): Time in microseconds to sleep after no messages are found
     *  * time_limit: The time limit in seconds the worker can handle new messages
     *  * stop_when_empty (default: false): Whether to stop once the receivers have no message left (a receiver cooling down, paused or failing to fetch counts as having none), after handling the messages in flight and the pending batches
     *  * queues: The queue names to consume from, instead of consuming from all queues. When this is used, all receivers must implement the QueueReceiverInterface
     */
    public function run(array $options = []): void
    {
        $options = array_merge([
            'sleep' => 1000000,
            'time_limit' => null,
            'stop_when_empty' => false,
        ], $options);
        $queueNames = $options['queues'] ?? null;
        $endTime = null !== $options['time_limit'] ? $this->now() + $options['time_limit'] : null;
        $bufferedEnvelopes = [];
        $waitingReceipts = [];

        $this->metadata->set(['queueNames' => $queueNames]);

        $this->logger?->info('Starting worker.', ['transport_names' => $this->metadata->getTransportNames()]);
        $this->eventDispatcher?->dispatch(new WorkerStartedEvent($this, null === $endTime ? null : (float) $endTime, $options['sleep']));

        if ($queueNames) {
            // if queue names are specified, all receivers must implement the QueueReceiverInterface
            foreach ($this->receivers as $transportName => $receiver) {
                if (!$receiver instanceof QueueReceiverInterface) {
                    throw new RuntimeException(\sprintf('Receiver for "%s" does not implement "%s".', $transportName, QueueReceiverInterface::class));
                }
            }
        }

        try {
            try {
                while (!$this->shouldStop) {
                    if (null !== $endTime && $this->now() >= $endTime) {
                        $this->logger?->info('Worker stopped due to time limit of {timeLimit}s exceeded', ['timeLimit' => $options['time_limit']]);
                        break;
                    }

                    $envelopeHandled = false;
                    $envelopeHandledStart = $this->now();
                    $fetchSize = max(1, $options['fetch_size'] ?? 1);

                    if ($this->messageExecutionStrategy->shouldPauseConsumption()
                        && $this->messageExecutionStrategy->wait($this->completionCallback)
                    ) {
                        if ($this->shouldStop) {
                            break;
                        }

                        continue;
                    }

                    // drain buffered envelopes first: they are already off the broker and must not
                    // be starved by fetching new messages from higher-priority receivers
                    $receivers = $bufferedEnvelopes ? array_intersect_key($this->receivers, $bufferedEnvelopes) + $this->receivers : $this->receivers;

                    foreach ($receivers as $transportName => $receiver) {
                        if ($envelopes = $bufferedEnvelopes[$transportName] ?? null) {
                            unset($bufferedEnvelopes[$transportName]);
                            // advance past the last handled envelope now that the worker is ready
                            // again; lazy receivers fetch from the broker only at this point
                            $envelopes->next();

                            // the buffer is drained: poll the receivers again, in their order of priority
                            if (!$envelopes->valid()) {
                                continue 2;
                            }
                        } else {
                            if ($this->transportPauser?->isPaused($transportName)) {
                                if (!isset($this->pausedTransports[$transportName])) {
                                    $this->pausedTransports[$transportName] = true;
                                    $this->logger?->info('Transport {transport} is paused, skipping it until it is resumed.', ['transport' => $transportName]);
                                }

                                // a pause is a cooldown that ends at an unknown time
                                $status = CooldownStatus::indefinite();
                            } else {
                                $status = ($this->cooldownStrategies[$transportName] ?? null)?->checkStatus($transportName);
                            }

                            if ($status?->isCoolingDown()) {
                                $previousStatus = $this->coolingDownTransports[$transportName] ?? null;

                                // a transport can be paused during a cooldown: its end is not known anymore
                                if (!$previousStatus || ($previousStatus->getEnd() && !$status->getEnd())) {
                                    $this->eventDispatcher?->dispatch(new WorkerTransportCoolingDownEvent($transportName, $status));
                                }

                                $this->coolingDownTransports[$transportName] = $status;

                                continue;
                            }

                            unset($this->coolingDownTransports[$transportName]);

                            if (isset($this->pausedTransports[$transportName])) {
                                unset($this->pausedTransports[$transportName]);
                                $this->logger?->info('Transport {transport} is not paused anymore, consuming it again.', ['transport' => $transportName]);
                            }

                            $envelopes = $this->fetch($transportName, $receiver, $queueNames, $fetchSize);

                            if (($keepalive = $receiver instanceof KeepaliveReceiverInterface && !$receiver instanceof ConnectionKeepaliveReceiverInterface) || $receiver instanceof ReleasableReceiverInterface) {
                                // the transport delivered the whole batch: keep alive the messages that wait for their turn too,
                                // and remember them to release the ones that are still waiting when the worker stops
                                $batch = [];

                                foreach ($envelopes as $envelope) {
                                    $batch[] = $envelope;
                                    $waitingReceipts[$transportName][] = [$receipt = new \stdClass(), $envelope];

                                    if ($keepalive) {
                                        $this->keepalives[$receipt] = [$transportName, $envelope];
                                    }
                                }

                                $envelopes = new \ArrayIterator($batch);
                            }

                            $envelopes->rewind();
                        }

                        for (; $envelopes->valid(); $envelopes->next()) {
                            $envelope = $envelopes->current();
                            $envelopeHandled = true;

                            $receipt = $waitingReceipts[$transportName][0][0] ?? new \stdClass();

                            if ($receiver instanceof ConnectionKeepaliveReceiverInterface) {
                                $this->keepalives[$receipt] = [$transportName, $envelope];
                            }

                            $this->rateLimit($transportName);

                            if (isset($waitingReceipts[$transportName][0])) {
                                // from here on, the message is not waiting anymore: it is not released when the worker stops or fails
                                array_shift($waitingReceipts[$transportName]);
                            }

                            $this->handleMessage($envelope, $transportName, $receipt, $options['bus_name'] ?? null);
                            $this->eventDispatcher?->dispatch(new WorkerRunningEvent($this, false));

                            if ($this->messageExecutionStrategy->shouldPauseConsumption()) {
                                $bufferedEnvelopes[$transportName] = $envelopes;

                                break 2;
                            }

                            if ($this->shouldStop || (null !== $endTime && $this->now() >= $endTime)) {
                                break 2;
                            }
                        }

                        // after handling a single receiver, quit and start the loop again
                        // this should prevent multiple lower priority receivers from
                        // blocking too long before the higher priority are checked
                        if ($envelopeHandled) {
                            break;
                        }
                    }

                    if (!$envelopeHandled && $this->flush(false)) {
                        continue;
                    }

                    if (!$this->flush(30.0) && !$envelopeHandled) {
                        if ($options['stop_when_empty']) {
                            // the messages in flight and the pending batches can dispatch new messages
                            if ($this->flush(true)) {
                                continue;
                            }

                            if ($this->coolingDownTransports) {
                                $this->logger?->info('Worker stopped because no message was available outside of the transports that are cooling down or paused: {transports}', ['transports' => implode(', ', array_keys($this->coolingDownTransports))]);
                            } else {
                                $this->logger?->info('Worker stopped because no message was available');
                            }

                            break;
                        }

                        $event = new WorkerRunningEvent($this, true);
                        $this->eventDispatcher?->dispatch($event);

                        if ($this->shouldStop || $event->shouldSkipSleep()) {
                            continue;
                        }

                        if (0 < $sleep = (int) ($options['sleep'] - 1e6 * ($this->now() - $envelopeHandledStart))) {
                            if (null !== $endTime) {
                                $sleep = min($sleep, (int) ceil(1e6 * ($endTime - $this->now())));
                            }

                            foreach ($this->coolingDownTransports as $status) {
                                if ($end = $status->getEnd()) {
                                    $sleep = (int) min($sleep, ceil(1e6 * ((float) $end->format('U.u') - $this->now())));
                                }
                            }

                            if (0 < $sleep) {
                                $sleepStart = $this->now();

                                // messages in flight are acknowledged as soon as they are handled, instead of after the sleep
                                if (!$this->messageExecutionStrategy->wait($this->completionCallback, $sleep / 1e6)) {
                                    $sleep -= (int) (1e6 * ($this->now() - $sleepStart));

                                    if (0 < $sleep) {
                                        $this->clock->sleep($sleep / 1e6);
                                    }
                                }
                            }
                        }
                    }
                }
            } finally {
                // the rest of the batches is not handled when the worker stops or fails
                $this->releaseWaitingMessages($waitingReceipts);
            }

            $this->flush(true);
            $this->eventDispatcher?->dispatch(new WorkerStoppedEvent($this));
        } finally {
            $this->closeReceivers();
        }
    }

    /**
     * @return \Generator<Envelope>
     */
    private function fetch(string $transportName, ReceiverInterface $receiver, ?array $queueNames, int $fetchSize): \Generator
    {
        try {
            if ($queueNames) {
                /** @var QueueReceiverInterface $receiver */
                $envelopes = $receiver->getFromQueues($queueNames, $fetchSize);
            } else {
                $envelopes = $receiver->get($fetchSize);
            }

            yield from $envelopes;
        } catch (TransportException $e) {
            if (!$cooldownStrategy = $this->cooldownStrategies[$transportName] ?? null) {
                throw $e;
            }

            $this->logger?->warning('Fetching messages from transport {transport} failed: {error}', ['transport' => $transportName, 'error' => $e->getMessage(), 'exception' => $e]);
            $cooldownStrategy->recordFailure($transportName, null, $e);
        }
    }

    private function handleMessage(Envelope $envelope, string $transportName, object $receipt, ?string $busName = null): void
    {
        $event = new WorkerMessageReceivedEvent($envelope, $transportName);
        $this->eventDispatcher?->dispatch($event);
        $envelope = $event->getEnvelope();

        if (!$event->shouldHandle()) {
            unset($this->keepalives[$receipt]);

            return;
        }

        if (null !== $busName && $busName !== $envelope->last(BusNameStamp::class)?->getBusName()) {
            $envelope = $envelope->withoutAll(BusNameStamp::class)->with(new BusNameStamp($busName));
        }

        $onHandled = new MessageExecutionCallback(
            function (Envelope $envelope, string $transportName, bool &$acked, ?\Throwable $e = null) use ($receipt): void {
                $this->preAck($envelope, $transportName, $acked, $e, $receipt);
            },
            function (string $transportName, Envelope $envelope, ?\Throwable $e = null, ?\Closure $combine = null) use ($receipt): void {
                $this->acks[] = [$transportName, $envelope, $e, $combine, $receipt];
            },
        );

        $this->messageExecutionStrategy->execute(
            $envelope->with(new ReceivedStamp($transportName), new ConsumedByWorkerStamp()),
            $transportName,
            $onHandled,
        );
    }

    private function enqueueAck(string $transportName, Envelope $envelope, ?\Throwable $e = null, ?\Closure $combine = null): void
    {
        $this->acks[] = [$transportName, $envelope, $e, $combine];
    }

    private function preAck(Envelope $envelope, string $transportName, bool &$acked, ?\Throwable $e = null, ?object $receipt = null): void
    {
        $receipt ??= $this->findReceipt($envelope, $transportName);
        $noAutoAckStamp = $envelope->last(NoAutoAckStamp::class);

        if (!$acked && !$noAutoAckStamp) {
            $this->acks[] = [$transportName, $envelope, $e, null, $receipt];
        } elseif ($noAutoAckStamp) {
            $this->unacks ??= new DeferredBatchMessageQueue();
            foreach ($envelope->all(NoAutoAckStamp::class) as $stamp) {
                $this->batchReceipts[$stamp] = $receipt;
                $this->unacks->add($stamp->getHandlerDescriptor()->getBatchHandler(), $transportName, $envelope, $acked, $this->now());
            }
        }

        $this->ack();
    }

    private function ack(): bool
    {
        $acks = $this->acks;
        $this->acks = [];
        $batch = [];
        $receipts = [];
        $batchTransport = null;

        foreach ($acks as $ack) {
            $receipt = $ack[4] ?? $this->findReceipt($ack[1], $ack[0]);
            $combine = $ack[3] ?? null;
            if ($combine && !$ack = $combine([$ack])) {
                continue;
            }

            [$transportName, $envelope, $e] = $ack;
            $receiver = $this->receivers[$transportName];

            // Keep the order of acknowledgements and failures, including the calls to the cooldown strategy.
            if ($batch && (null !== $e || $batchTransport !== $transportName)) {
                $this->ackBatch($batchTransport, $batch, $receipts);
                $batch = $receipts = [];
            }

            if (null !== $e) {
                if ($rejectFirst = $e instanceof RejectRedeliveredMessageException) {
                    // redelivered messages are rejected first so that continuous failures in an event listener or while
                    // publishing for retry does not cause infinite redelivery loops
                    unset($this->keepalives[$receipt]);
                    $receiver->reject($envelope);
                }

                if ($e instanceof EnvelopeAwareExceptionInterface && null !== $e->getEnvelope()) {
                    // Re-dispatch failed delayed messages without repeating handlers from earlier attempts.
                    $envelope = $e instanceof DelayedMessageHandlingException
                        ? $e->getEnvelope()->withoutAll(HandledStamp::class)->with(...$envelope->all(HandledStamp::class))
                        : $e->getEnvelope();
                }

                $failedEvent = new WorkerMessageFailedEvent($envelope, $transportName, $e);

                $this->eventDispatcher?->dispatch($failedEvent);
                $envelope = $failedEvent->getEnvelope();

                if (!$rejectFirst) {
                    unset($this->keepalives[$receipt]);

                    if ($failedEvent->willRetry()) {
                        $receiver->ack($envelope);
                    } else {
                        $receiver->reject($envelope);
                    }
                }

                // the strategy gets the envelope stamped by the listeners of the failed event, the retry listener included
                ($this->cooldownStrategies[$transportName] ?? null)?->recordFailure($transportName, $envelope, $e);

                continue;
            }

            try {
                $handledEvent = new WorkerMessageHandledEvent($envelope, $transportName);
                $this->eventDispatcher?->dispatch($handledEvent);
                $envelope = $handledEvent->getEnvelope();

                if (null !== $this->logger) {
                    $message = $envelope->getMessage();
                    $context = [
                        'class' => $message::class,
                        'message_id' => $envelope->last(TransportMessageIdStamp::class)?->getId(),
                    ];
                    $this->logger->info('{class} was handled successfully (acknowledging to transport).', $context);
                }
            } catch (\Throwable $failure) {
                if ($batch) {
                    $this->ackBatch($batchTransport, $batch, $receipts);
                }

                throw $failure;
            }

            if (($combine || 1 < \count($acks)) && $receiver instanceof BatchAcknowledgingReceiverInterface) {
                $batchTransport = $transportName;
                $batch[] = $envelope;
                $receipts[] = $receipt;

                continue;
            }

            unset($this->keepalives[$receipt]);
            $receiver->ack($envelope);
            ($this->cooldownStrategies[$transportName] ?? null)?->recordSuccess($transportName, $envelope);
        }

        if ($batch) {
            $this->ackBatch($batchTransport, $batch, $receipts);
        }

        return (bool) $acks;
    }

    private function rateLimit(string $transportName): void
    {
        if (!$this->rateLimiters) {
            return;
        }

        if (!\array_key_exists($transportName, $this->rateLimiters)) {
            return;
        }

        /** @var LimiterInterface $rateLimiter */
        $rateLimiter = $this->rateLimiters[$transportName]->create();
        if ($rateLimiter->consume()->isAccepted()) {
            return;
        }

        $this->logger?->info('Transport {transport} is being rate limited, waiting for token to become available...', ['transport' => $transportName]);

        $this->eventDispatcher?->dispatch(new WorkerRateLimitedEvent($rateLimiter, $transportName));
        $reservation = $rateLimiter->reserve();

        do {
            $reservation->wait();
            // signals, like the keepalive ones, interrupt the wait: only the ones that stop the worker should end it
            // wait() can't sleep for less than a microsecond
        } while (!$this->shouldStop && 1e-6 <= $reservation->getWaitDuration());
    }

    private function flush(bool|float $force): bool
    {
        $flushed = $this->messageExecutionStrategy->flush($this->completionCallback, $force);

        if (!$this->unacks?->hasPending()) {
            return $flushed;
        }

        $unacks = $this->unacks->popFlushable($force, $this->now());

        if (!$unacks->count()) {
            return $flushed;
        }

        foreach ($unacks as $handler) {
            $deferredMessage = $unacks[$handler];
            $transportName = $deferredMessage->context;
            $envelope = $deferredMessage->envelope;
            $receipt = $this->batchReceipts[$envelope->last(NoAutoAckStamp::class)];
            $heldAcks = \count($this->acks);
            try {
                $e = null;
                $this->bus->dispatch($envelope->withoutAll(AckStamp::class)->with(new FlushBatchHandlersStamp(true === $force || !\is_bool($force))));
            } catch (\Throwable $e) {
                $this->failHeldAcks($heldAcks);

                if (!$deferredMessage->acked) {
                    $envelope = $envelope->withoutAll(NoAutoAckStamp::class);

                    if ($e instanceof HandlerFailedException) {
                        // a retry must run the batch handlers whose flush failed
                        $failed = $e->getWrappedExceptions();
                        $envelope = $envelope->withoutAll(HandledStamp::class)->with(...array_filter($envelope->all(HandledStamp::class), static fn (HandledStamp $stamp) => !isset($failed[$stamp->getHandlerName()])));
                        $e = new HandlerFailedException($envelope, $failed);
                    }

                    if ($ackStamp = $envelope->last(AckStamp::class)) {
                        // the acks that the batch sent during the flush come first, and this failure is ignored when they already gave the message its outcome
                        $ackStamp->ack($envelope, $e);
                    } else {
                        $this->acks[] = [$transportName, $envelope, $e, null, $receipt];
                    }
                }
                continue;
            }

            if ($deferredMessage->acked) {
                continue;
            }
            $noAutoAckStamp = $envelope->last(NoAutoAckStamp::class);

            if (!$noAutoAckStamp) {
                $this->acks[] = [$transportName, $envelope, $e, null, $receipt];
            } elseif ($noAutoAckStamp) {
                $this->unacks ??= new DeferredBatchMessageQueue();
                // skipping an idle flush must not delay the forced one
                $this->unacks->add($handler, $transportName, $envelope, $deferredMessage->acked, $force ? $this->now() : $deferredMessage->queuedAt);
            }
        }

        return $this->ack() || $flushed;
    }

    public function stop(): void
    {
        $this->logger?->info('Stopping worker.', ['transport_names' => $this->metadata->getTransportNames()]);

        $this->shouldStop = true;
    }

    public function keepalive(?int $seconds): void
    {
        foreach ($this->keepalives as $message) {
            [$transportName, $envelope] = $this->keepalives[$message];
            $receiver = $this->receivers[$transportName];

            if (!$receiver instanceof KeepaliveReceiverInterface) {
                throw new RuntimeException(\sprintf('Receiver for "%s" does not implement "%s".', $transportName, KeepaliveReceiverInterface::class));
            }

            $context = [
                'transport' => $transportName,
                'message_id' => $envelope->last(TransportMessageIdStamp::class)?->getId(),
            ];
            $this->logger?->info('Sending keepalive request.', $context);

            try {
                $receiver->keepalive($envelope, $seconds);
            } catch (\Throwable $e) {
                // the alarm is raised at any point of the program, so an error thrown from here
                // surfaces wherever the worker happened to be: it stops the worker, or it is read
                // as a failure of the message that was being handled at that moment
                $this->logger?->warning('Keepalive request failed: {error}', $context + ['error' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    public function getMetadata(): WorkerMetadata
    {
        return $this->metadata;
    }

    private function now(): float
    {
        $now = $this->clock->now();

        return \PHP_INT_SIZE >= 8 ? $now->getTimestamp() + $now->getMicrosecond() / 1e6 : (float) $now->format('U.u');
    }

    /**
     * @param non-empty-list<Envelope> $envelopes
     * @param non-empty-list<object>   $receipts
     */
    private function ackBatch(string $transportName, array $envelopes, array $receipts): void
    {
        foreach ($receipts as $receipt) {
            unset($this->keepalives[$receipt]);
        }

        /** @var BatchAcknowledgingReceiverInterface $receiver */
        $receiver = $this->receivers[$transportName];
        $receiver->ackBatch($envelopes);

        if ($strategy = $this->cooldownStrategies[$transportName] ?? null) {
            foreach ($envelopes as $envelope) {
                $strategy->recordSuccess($transportName, $envelope);
            }
        }
    }

    /**
     * Turns the acks that messages sent during a failed dispatch into failures.
     *
     * Their batch was flushed during that dispatch, so what the batch did for them may have been undone.
     * The acks held from $offset on are the ones sent during that dispatch.
     */
    private function failHeldAcks(int $offset): void
    {
        foreach (\array_slice($this->acks, $offset, null, true) as $i => [$transportName, $envelope, $e]) {
            if (null !== $e || !$stamp = $envelope->last(HandledStamp::class)) {
                continue;
            }

            $stamps = $envelope->all(HandledStamp::class);
            array_pop($stamps);
            $envelope = $envelope->withoutAll(HandledStamp::class)->with(...$stamps);
            $e = new RuntimeException(\sprintf('The batch of "%s" was flushed during the dispatch of another message, and that dispatch failed.', $stamp->getHandlerName()));
            $this->acks[$i] = [$transportName, $envelope, new HandlerFailedException($envelope, [$stamp->getHandlerName() => $e])] + $this->acks[$i];
        }
    }

    private function findReceipt(Envelope $envelope, string $transportName): object
    {
        foreach ($this->keepalives as $receipt) {
            [$name, $received] = $this->keepalives[$receipt];
            if ($name === $transportName && $received->getMessage() === $envelope->getMessage()) {
                return $receipt;
            }
        }

        return new \stdClass();
    }

    /**
     * Stops keeping alive the fetched messages the worker did not start handling, and gives them back to the receivers that can make them available again.
     *
     * @param array<string, list<array{0: object, 1: Envelope}>> $waitingReceipts
     */
    private function releaseWaitingMessages(array $waitingReceipts): void
    {
        foreach ($waitingReceipts as $transportName => $receipts) {
            $receiver = $this->receivers[$transportName];
            $release = $receiver instanceof ReleasableReceiverInterface;

            foreach ($receipts as [$receipt, $envelope]) {
                unset($this->keepalives[$receipt]);

                if (!$release) {
                    continue;
                }

                try {
                    $receiver->release($envelope);
                } catch (\Throwable $e) {
                    // the messages that are left come back when the transport gives up on their delivery, as they did before
                    $release = false;
                    $this->logger?->warning('Releasing the messages of the transport "{transport}" failed: {error}', ['transport' => $transportName, 'error' => $e->getMessage(), 'exception' => $e]);
                }
            }
        }
    }

    private function closeReceivers(): void
    {
        foreach ($this->receivers as $transportName => $receiver) {
            if (!$receiver instanceof CloseableTransportInterface) {
                continue;
            }

            try {
                $receiver->close();
            } catch (\Throwable $e) {
                $this->logger?->warning('Closing the transport "{transport}" failed: {error}', ['transport' => $transportName, 'error' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }
}
