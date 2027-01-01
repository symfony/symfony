<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\OpenTelemetry\Internal;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;

/**
 * @internal
 */
final class Operation
{
    private readonly float $start;
    private readonly SpanInterface $span;
    private bool $ended = false;
    public readonly ContextInterface $context;

    /**
     * @param SpanKind::KIND_* $kind
     */
    public function __construct(
        TracerInterface $tracer,
        private readonly ?HistogramInterface $duration,
        string $name,
        int $kind,
        private readonly array $attributes = [],
        ?ContextInterface $parent = null,
    ) {
        $this->start = hrtime(true);
        $parent ??= Context::getCurrent();

        try {
            $span = $tracer->spanBuilder($name)->setSpanKind($kind)->setParent($parent)->setAttributes($attributes)->startSpan();
        } catch (\Throwable) {
            $span = Span::getInvalid();
        }

        $this->span = $span;
        $this->context = $span->storeInContext($parent);
    }

    public static function histogram(?MeterInterface $meter, string $name): ?HistogramInterface
    {
        try {
            return $meter?->createHistogram($name, 's');
        } catch (\Throwable) {
            return null;
        }
    }

    public static function method(string $method): string
    {
        return match ($method) {
            'GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'OPTIONS', 'TRACE', 'CONNECT' => $method,
            default => '_OTHER',
        };
    }

    public static function parent(?string $traceparent): ContextInterface
    {
        return null === $traceparent ? Context::getRoot() : TraceContextPropagator::getInstance()->extract(['traceparent' => $traceparent], null, Context::getRoot());
    }

    public function traceparent(): ?string
    {
        $carrier = [];
        TraceContextPropagator::getInstance()->inject($carrier, null, $this->context);

        return $carrier['traceparent'] ?? null;
    }

    public function finish(string $outcome, ?int $status = null, ?int $retries = null): void
    {
        if ($this->ended) {
            return;
        }

        $this->ended = true;
        $elapsed = (hrtime(true) - $this->start) / 1e9;
        $attributes = $this->attributes + ['symfony.outcome' => $outcome];
        if (null !== $status && 100 <= $status && 599 >= $status) {
            $attributes['http.response.status_code'] = $status;
        }

        try {
            $this->span->setAttributes($attributes);
            if (null !== $retries) {
                $this->span->setAttribute('symfony.retry_count', $retries);
            }
            if ('error' === $outcome) {
                $this->span->setStatus(StatusCode::STATUS_ERROR);
            }
            $this->span->end();
        } catch (\Throwable) {
            // Export failures must not change the application's result.
        }

        try {
            $this->duration?->record($elapsed, $attributes, $this->context);
        } catch (\Throwable) {
            // A metric exporter can fail independently of tracing.
        }
    }
}
