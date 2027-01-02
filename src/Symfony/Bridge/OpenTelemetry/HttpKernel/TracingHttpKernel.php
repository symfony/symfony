<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\OpenTelemetry\HttpKernel;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use Symfony\Bridge\OpenTelemetry\Internal\Operation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\TerminableInterface;

/**
 * Instruments the main request up to the point where the kernel returns its response.
 */
final class TracingHttpKernel implements HttpKernelInterface, TerminableInterface
{
    private readonly ?HistogramInterface $duration;

    public function __construct(
        private readonly HttpKernelInterface $kernel,
        private readonly TracerInterface $tracer,
        ?MeterInterface $meter = null,
        private readonly bool $trustIncomingTraceparent = false,
    ) {
        $this->duration = Operation::histogram($meter, 'http.server.request.duration');
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        if (self::MAIN_REQUEST !== $type) {
            return $this->kernel->handle($request, $type, $catch);
        }

        $method = Operation::method($request->getRealMethod());
        $parent = Operation::parent($this->trustIncomingTraceparent ? $request->headers->get('traceparent') : null);
        $operation = new Operation($this->tracer, $this->duration, $method, SpanKind::KIND_SERVER, ['http.request.method' => $method], $parent);
        $scope = $operation->context->activate();
        $status = null;

        try {
            $response = $this->kernel->handle($request, $type, $catch);
            $status = $response->getStatusCode();

            return $response;
        } finally {
            $scope->detach();
            $operation->finish(null === $status || 500 <= $status ? 'error' : 'success', $status);
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($this->kernel instanceof TerminableInterface) {
            $this->kernel->terminate($request, $response);
        }
    }
}
