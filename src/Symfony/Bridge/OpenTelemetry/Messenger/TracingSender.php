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
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * Decorates the sender for a trusted asynchronous transport.
 */
final class TracingSender implements SenderInterface
{
    private readonly ?HistogramInterface $duration;

    public function __construct(
        private readonly SenderInterface $sender,
        private readonly TracerInterface $tracer,
        ?MeterInterface $meter = null,
    ) {
        $this->duration = Operation::histogram($meter, 'symfony.messenger.send.duration');
    }

    public function send(Envelope $envelope): Envelope
    {
        $operation = new Operation($this->tracer, $this->duration, 'messenger send', SpanKind::KIND_PRODUCER);
        $scope = $operation->context->activate();

        try {
            $envelope = $envelope->withoutAll(TraceContextStamp::class);
            if (null !== $parent = $operation->traceparent()) {
                $envelope = $envelope->with(new TraceContextStamp($parent));
            }

            return $sent = $this->sender->send($envelope);
        } finally {
            $scope->detach();
            $operation->finish(isset($sent) ? 'success' : 'error');
        }
    }
}
