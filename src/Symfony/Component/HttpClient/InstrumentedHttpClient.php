<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient;

use Symfony\Component\HttpClient\Internal\RequestObservation;
use Symfony\Component\HttpClient\Response\InstrumentedResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Observes a request until its response is consumed, canceled or fails.
 *
 * Wrap a RetryableHttpClient to observe a single request across all retry attempts.
 * The observer receives the HTTP method and returns a callback for this request.
 * The callback receives the outcome and the available numeric transfer statistics.
 * HTTP error statuses are completed transfers when the body is fully consumed.
 * Dropping an unread response counts as cancellation. Observer exceptions are ignored.
 */
final class InstrumentedHttpClient implements HttpClientInterface, ResetInterface
{
    use DecoratorTrait;

    /**
     * @param \Closure(string): (\Closure('completed'|'canceled'|'failed', array<string, int|float>): void) $observer
     */
    public function __construct(HttpClientInterface $client, private readonly \Closure $observer)
    {
        $this->client = $client;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        try {
            $observation = new RequestObservation(($this->observer)($method));
        } catch (\Throwable) {
            $observation = null;
        }

        try {
            return new InstrumentedResponse($this, $this->client->request($method, $url, $options), $observation);
        } catch (\Throwable $e) {
            $observation?->finish('failed');

            throw $e;
        }
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        if ($responses instanceof ResponseInterface) {
            $responses = [$responses];
        }

        return new ResponseStream(InstrumentedResponse::stream($this->client, $responses, $timeout));
    }
}
