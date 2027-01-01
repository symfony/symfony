<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\OpenTelemetry\HttpClient;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use Symfony\Bridge\OpenTelemetry\Internal\Operation;
use Symfony\Bridge\OpenTelemetry\Internal\ResponseObserver;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Traces one logical HTTP request while its response is consumed.
 */
final class TracingHttpClient implements HttpClientInterface, ResetInterface
{
    use AsyncDecoratorTrait;

    private readonly ?HistogramInterface $duration;
    private array $defaults = [];
    private bool $hasTraceHeaders = false;

    /**
     * @param list<string> $propagationOrigins Trusted origins without trailing slashes, used only with max_redirects set to zero
     */
    public function __construct(
        HttpClientInterface $client,
        private readonly TracerInterface $tracer,
        ?MeterInterface $meter = null,
        private readonly array $propagationOrigins = [],
    ) {
        $this->client = $client;
        $this->duration = Operation::histogram($meter, 'http.client.request.duration');
    }

    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->hasTraceHeaders = $this->hasTraceHeaders || self::hasTraceHeaders($options['headers'] ?? []);
        $clone->client = $this->client->withOptions($options);
        $clone->defaults = array_intersect_key($options, ['buffer' => true, 'max_redirects' => true]) + $this->defaults;

        return $clone;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $options += $this->defaults;
        $name = Operation::method($method);
        $operation = new Operation($this->tracer, $this->duration, $name, SpanKind::KIND_CLIENT, ['http.request.method' => $name]);

        try {
            if (0 === ($options['max_redirects'] ?? null) && $this->shouldPropagate($url) && !self::hasTraceHeaders($options['headers'] ?? []) && null !== $parent = $operation->traceparent()) {
                $options['headers']['traceparent'] = $parent;
            }

            return new AsyncResponse($this->client, $method, $url, $options, new ResponseObserver($operation));
        } catch (\Throwable $e) {
            $operation->finish('error');

            throw $e;
        }
    }

    private function shouldPropagate(string $url): bool
    {
        if ($this->hasTraceHeaders) {
            return false;
        }

        foreach ($this->propagationOrigins as $origin) {
            if ($url === $origin || str_starts_with($url, $origin.'/')) {
                return true;
            }
        }

        return false;
    }

    private static function hasTraceHeaders(mixed $headers): bool
    {
        if (!\is_array($headers)) {
            return true;
        }

        foreach ($headers as $key => $value) {
            $name = \is_string($key) ? $key : (\is_string($value) ? explode(':', $value, 2)[0] : '');
            if (\in_array(strtolower(trim($name)), ['traceparent', 'tracestate'], true)) {
                return true;
            }
        }

        return false;
    }
}
