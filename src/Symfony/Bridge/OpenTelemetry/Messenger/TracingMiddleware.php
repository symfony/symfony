<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\OpenTelemetry\Messenger;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use Symfony\Bridge\OpenTelemetry\Internal\Operation;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Scopes the trace to one received message, including the downstream middleware.
 */
final class TracingMiddleware implements MiddlewareInterface
{
    private readonly ?HistogramInterface $duration;

    public function __construct(
        private readonly TracerInterface $tracer,
        ?MeterInterface $meter = null,
    ) {
        $this->duration = Operation::histogram($meter, 'symfony.messenger.process.duration');
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (!$envelope->last(ReceivedStamp::class) || $envelope->last(FlushBatchHandlersStamp::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        $parent = Operation::parent($envelope->last(TraceContextStamp::class)?->traceparent);
        $operation = new Operation($this->tracer, $this->duration, 'messenger process', SpanKind::KIND_CONSUMER, [], $parent);
        $scope = $operation->context->activate();

        try {
            return $handled = $stack->next()->handle($envelope, $stack);
        } finally {
            $scope->detach();
            $operation->finish(isset($handled) ? 'success' : 'error');
        }
    }
}
