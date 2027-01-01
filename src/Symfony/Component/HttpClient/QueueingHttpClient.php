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

use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Internal\QueueingClientState;
use Symfony\Component\HttpClient\Response\QueuedResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ShutdownInterface;

/**
 * Queues requests to limit the number of active responses.
 *
 * Requests beyond the limit start when their responses are read.
 * Queued requests are validated when they start.
 * Queued requests don't time out while the active responses they wait for are not idle.
 * Use the "max_duration" option for responses that could otherwise keep their slot forever.
 * Reading responses out of order can store earlier bodies in temporary files.
 * The limit does not bound memory used by buffered responses.
 */
final class QueueingHttpClient implements HttpClientInterface, ShutdownInterface
{
    use DecoratorTrait {
        withOptions as private withClientOptions;
        reset as private resetClient;
    }

    private QueueingClientState $state;
    private array $defaultOptions = [];

    public function __construct(HttpClientInterface $client, int $maxConcurrentRequests = 100)
    {
        if (1 > $maxConcurrentRequests) {
            throw new InvalidArgumentException('The maximum number of concurrent requests must be greater than zero.');
        }

        $this->client = $client;
        $this->state = new QueueingClientState($maxConcurrentRequests);
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $response = new QueuedResponse($this->state, $this->client, $method, $url, $options + $this->defaultOptions);
        $this->state->add($response);

        return $response;
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return new ResponseStream(QueuedResponse::stream($responses instanceof ResponseInterface ? [$responses] : $responses, $timeout));
    }

    public function withOptions(array $options): static
    {
        $clone = $this->withClientOptions($options);
        $clone->defaultOptions = array_intersect_key($options, ['buffer' => true, 'user_data' => true, 'max_duration' => true]) + $this->defaultOptions;

        return $clone;
    }

    public function reset(bool $shutdown = false): void
    {
        $this->resetClient($shutdown);
    }
}
