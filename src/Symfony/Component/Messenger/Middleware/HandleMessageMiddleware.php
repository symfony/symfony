<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Middleware;

use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\HandlerFailureEvent;
use Symfony\Component\Messenger\Event\HandlerStartingEvent;
use Symfony\Component\Messenger\Event\HandlerSuccessEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\InvalidMessageSignatureException;
use Symfony\Component\Messenger\Exception\LogicException;
use Symfony\Component\Messenger\Exception\NoHandlerForMessageException;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;
use Symfony\Component\Messenger\Stamp\AckStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;

/**
 * @author Samuel Roze <samuel.roze@gmail.com>
 */
class HandleMessageMiddleware implements MiddlewareInterface
{
    use LoggerAwareTrait;

    public function __construct(
        private HandlersLocatorInterface $handlersLocator,
        private bool $allowNoHandlers = false,
        private ?ClockInterface $clock = null,
        private ?EventDispatcherInterface $dispatcher = null,
    ) {
    }

    /**
     * @throws NoHandlerForMessageException When no handler is found and $allowNoHandlers is false
     */
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $handler = null;
        $message = $envelope->getMessage();

        $context = [
            'class' => $message::class,
        ];

        $exceptions = [];
        $alreadyHandled = false;
        $handledStamps = [];
        foreach ($this->handlersLocator->getHandlers($envelope) as $handlerDescriptor) {
            // a flush dispatch never runs handlers, since the envelope of a failed message can miss the stamps of the handlers that succeeded
            if ($envelope->last(FlushBatchHandlersStamp::class) || $this->messageHasAlreadyBeenHandled($envelope, $handlerDescriptor)) {
                $alreadyHandled = true;
                continue;
            }

            $this->dispatcher?->dispatch(new HandlerStartingEvent($envelope, $handlerDescriptor));

            $start = null !== $this->dispatcher ? hrtime(true) : 0;
            $e = null;
            $ack = null;
            $ackPending = false;

            try {
                $handler = $handlerDescriptor->getHandler();
                $batchHandler = $handlerDescriptor->getBatchHandler();

                if ($handlerDescriptor->getOption('sign') && !TrustStamp::isEnvelopeTrusted($envelope)) {
                    if ($envelope->last(TrustStamp::class)) {
                        throw new InvalidMessageSignatureException(\sprintf('Handler "%s" requires a verified signature, but message "%s" comes from data that was not verified.', $handlerDescriptor->getName(), $context['class']));
                    }

                    // transports that bypass the signing serializer add no TrustStamp
                    trigger_deprecation('symfony/messenger', '8.2', 'Handler "%s" requires a signature, but message "%s" comes from a transport that did not verify it. Handling such a message is deprecated, and the handler will refuse it in 9.0. Set the "sign" option of the transport to sign every message, or make the transport add "%s::trusted()" to the messages it creates in this process.', $handlerDescriptor->getName(), $context['class'], TrustStamp::class);
                }

                if ($batchHandler && $ackStamp = $envelope->last(AckStamp::class)) {
                    $dispatcher = $this->dispatcher;
                    $handledBefore = \count($handledStamps);
                    $ack = new Acknowledger(get_debug_type($batchHandler), static function (?\Throwable $e = null, $result = null) use ($envelope, $ackStamp, $handlerDescriptor, $dispatcher, $start, &$handledStamps, $handledBefore) {
                        if (null !== $e) {
                            $dispatcher?->dispatch(new HandlerFailureEvent($envelope, $handlerDescriptor, $e, (hrtime(true) - $start) / 1e9));
                            // a retry must skip the handlers that succeeded after this batch handler
                            // a nack sent during the dispatch must not wait for them, since outer middlewares may undo their work
                            $envelope = $envelope->with(...\array_slice($handledStamps, $handledBefore));
                            $e = new HandlerFailedException($envelope, [$handlerDescriptor->getName() => $e]);
                        } else {
                            $envelope = $envelope->with(HandledStamp::fromDescriptor($handlerDescriptor, $result));
                            $dispatcher?->dispatch(new HandlerSuccessEvent($envelope, $handlerDescriptor, (hrtime(true) - $start) / 1e9));
                        }

                        $ackStamp->ack($envelope, $e);
                    }, $this->clock, static fn () => $ackStamp->deferFlush($handlerDescriptor));

                    $result = $this->callHandler($handlerDescriptor, $envelope, $ack);

                    if (!\is_int($result) || 0 > $result) {
                        throw new LogicException(\sprintf('A handler implementing BatchHandlerInterface must return the size of the current batch as a positive integer, "%s" returned from "%s".', \is_int($result) ? $result : get_debug_type($result), get_debug_type($batchHandler)));
                    }

                    if (!$ack->isAcknowledged()) {
                        $ackPending = true;
                        $envelope = $envelope->with(new NoAutoAckStamp($handlerDescriptor));
                    } elseif ($ack->getError()) {
                        throw $ack->getError();
                    } else {
                        $result = $ack->getResult();
                    }
                } else {
                    $result = $this->callHandler($handlerDescriptor, $envelope, null);
                }

                $handledStamp = HandledStamp::fromDescriptor($handlerDescriptor, $result);
                $envelope = $envelope->with($handledStamp);
                if (!$ackPending) {
                    $handledStamps[] = $handledStamp;
                }
                $this->logger?->info('Message {class} handled by {handler}', $context + ['handler' => $handledStamp->getHandlerName()]);
            } catch (\Throwable $e) {
                $exceptions[$handlerDescriptor->getName()] = $e;
            }

            // a batch handler resolves its outcome through the acknowledger, at flush time
            // at the earliest, and the event is then dispatched by the callback above
            if (null !== $this->dispatcher && !$ack?->isAcknowledged()) {
                if (null !== $e) {
                    $this->dispatcher->dispatch(new HandlerFailureEvent($envelope, $handlerDescriptor, $e, (hrtime(true) - $start) / 1e9));
                } elseif (!$ackPending) {
                    $this->dispatcher->dispatch(new HandlerSuccessEvent($envelope, $handlerDescriptor, (hrtime(true) - $start) / 1e9));
                }
            }
        }

        if ($flushStamp = $envelope->last(FlushBatchHandlersStamp::class)) {
            foreach ($envelope->all(NoAutoAckStamp::class) as $stamp) {
                try {
                    $handler = $stamp->getHandlerDescriptor()->getBatchHandler();
                    $handler->flush($flushStamp->force());
                } catch (\Throwable $e) {
                    $exceptions[$stamp->getHandlerDescriptor()->getName()] = $e;
                }
            }
        }

        if (null === $handler && !$alreadyHandled) {
            if (!$this->allowNoHandlers) {
                throw new NoHandlerForMessageException(\sprintf('No handler for message "%s".', $context['class']));
            }

            $this->logger?->info('No handler for message {class}', $context);
        }

        if ($exceptions) {
            throw new HandlerFailedException($envelope, $exceptions);
        }

        return $stack->next()->handle($envelope, $stack);
    }

    private function messageHasAlreadyBeenHandled(Envelope $envelope, HandlerDescriptor $handlerDescriptor): bool
    {
        foreach ($envelope->all(HandledStamp::class) as $stamp) {
            if ($stamp->getHandlerName() === $handlerDescriptor->getName()) {
                return true;
            }
        }

        return false;
    }

    private function callHandler(HandlerDescriptor $handlerDescriptor, Envelope $envelope, ?Acknowledger $ack): mixed
    {
        $arguments = [$envelope->getMessage()];
        if (null !== $ack) {
            $arguments[] = $ack;
        }
        if (null !== $handlerArgumentsStamp = $envelope->last(HandlerArgumentsStamp::class)) {
            $arguments = [...$arguments, ...$handlerArgumentsStamp->getAdditionalArguments()];
        }
        foreach ($handlerDescriptor->getStampParameters() as $name => [$class, $allowsNull, $hasDefault, $position]) {
            if (\array_key_exists($position, $arguments) || \array_key_exists($name, $arguments)) {
                continue;
            }
            if (Envelope::class === $class) {
                $arguments[$name] = $envelope;
            } elseif (null !== $stamp = $envelope->last($class)) {
                $arguments[$name] = $stamp;
            } elseif (!$hasDefault) {
                if (!$allowsNull) {
                    throw new LogicException(\sprintf('Handler "%s" requires a "%s" stamp for argument "$%s", but the envelope carries none.', $handlerDescriptor->getName(), $class, $name));
                }
                $arguments[$name] = null;
            }
        }
        $handler = $handlerDescriptor->getHandler();

        return $handler(...$arguments);
    }
}
