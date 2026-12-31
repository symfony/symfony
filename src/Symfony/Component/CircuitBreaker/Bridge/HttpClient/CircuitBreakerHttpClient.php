<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\CircuitBreaker\Bridge\HttpClient;

use Symfony\Component\CircuitBreaker\CircuitBreakerInterface;
use Symfony\Component\CircuitBreaker\Exception\CircuitOpenException;
use Symfony\Component\CircuitBreaker\Outcome;
use Symfony\Component\HttpClient\AsyncDecoratorTrait;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Wrap a scoped client outside any retry policy to count one outcome per operation.
 *
 * @experimental
 */
final class CircuitBreakerHttpClient implements HttpClientInterface, ResetInterface
{
    use AsyncDecoratorTrait;

    public function __construct(HttpClientInterface $client, private readonly CircuitBreakerInterface $breaker)
    {
        $this->client = $client;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        try {
            $permit = $this->breaker->acquire();
        } catch (CircuitOpenException $e) {
            throw new TransportException($e->getMessage(), 0, $e);
        }

        try {
            return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use ($permit) {
                if (null !== $outcome = self::getOutcome($chunk, $context)) {
                    $this->breaker->complete($permit, $outcome);
                    $context->passthru();
                }

                yield $chunk;
            });
        } catch (\Throwable $e) {
            $this->breaker->complete($permit, $e instanceof TransportExceptionInterface ? Outcome::Failure : Outcome::Ignored);

            throw $e;
        }
    }

    private static function getOutcome(ChunkInterface $chunk, AsyncContext $context): ?Outcome
    {
        if ($context->getInfo('canceled')) {
            return Outcome::Ignored;
        }

        try {
            return match (true) {
                $chunk->isTimeout() => null,
                // A server exception can be thrown before the body is read.
                $chunk->isFirst() && $context->getStatusCode() >= 500 => Outcome::Failure,
                !$chunk->isLast() => null,
                $context->getStatusCode() >= 400 => Outcome::Ignored,
                default => Outcome::Success,
            };
        } catch (TransportExceptionInterface) {
            return Outcome::Failure;
        }
    }
}
