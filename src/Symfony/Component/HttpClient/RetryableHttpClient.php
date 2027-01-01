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

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\BlockedHostException;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Component\HttpClient\Internal\ArrayBodyCaster;
use Symfony\Component\HttpClient\Internal\HttpDateTrait;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\Retry\RetryStrategyInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Automatically retries failing HTTP requests.
 *
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class RetryableHttpClient implements HttpClientInterface, ResetInterface
{
    use AsyncDecoratorTrait;
    use HttpClientTrait;
    use HttpDateTrait;

    private RetryStrategyInterface $strategy;
    private array $baseUris = [];
    private array $resolveLists = [];
    private array $defaultBody = [];

    /**
     * @param int                   $maxRetries  The maximum number of retries per request
     * @param LimiterInterface|null $retryBudget A shared limiter consumed once per retry, including retries against another base URI
     */
    public function __construct(
        HttpClientInterface $client,
        ?RetryStrategyInterface $strategy = null,
        private int $maxRetries = 3,
        private ?LoggerInterface $logger = null,
        private ?LimiterInterface $retryBudget = null,
    ) {
        $this->client = $client;
        $this->strategy = $strategy ?? new GenericRetryStrategy();
    }

    public function withOptions(array $options): static
    {
        $clone = clone $this;

        if (\array_key_exists('base_uri', $options)) {
            if (\is_array($options['base_uri'])) {
                $clone->baseUris = $options['base_uri'];
                unset($options['base_uri']);
            } else {
                $clone->baseUris = [];
            }
        }

        if (\array_key_exists('body', $options)) {
            $clone->defaultBody = ['body' => $options['body']];
        }

        if (isset($options['resolve'])) {
            $options['resolve'] = $this->normalizeResolveHosts($options['resolve']);
        }

        foreach ($options['resolve'] ?? [] as $host => $addresses) {
            if (\is_array($addresses)) {
                $clone->resolveLists[$host] = $addresses;
                unset($options['resolve'][$host]);
            } else {
                unset($clone->resolveLists[$host]);
            }
        }

        $clone->maxRetries = (int) ($options['max_retries'] ?? $this->maxRetries);
        unset($options['max_retries']);

        $clone->client = $this->client->withOptions($options);

        return $clone;
    }

    /**
     * The "resolve" option also accepts a non-empty list of IP addresses per host.
     * Each retry uses the next address, cycling back to the first one when exhausted.
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $baseUris = \array_key_exists('base_uri', $options) ? $options['base_uri'] : $this->baseUris;
        $baseUris = \is_array($baseUris) ? $baseUris : [];
        $options = self::shiftBaseUri($options, $baseUris);

        if (isset($options['resolve'])) {
            $options['resolve'] = $this->normalizeResolveHosts($options['resolve']);
        }

        $resolveLists = [];
        foreach (($options['resolve'] ?? []) + $this->resolveLists as $host => $addresses) {
            if (!\is_array($addresses)) {
                continue;
            }

            if (!$addresses || !array_is_list($addresses)) {
                throw new InvalidArgumentException(\sprintf('Expected a non-empty list of IP addresses for host "%s".', $host));
            }
            foreach ($addresses as $address) {
                if (!\is_string($address) || !filter_var($address, \FILTER_VALIDATE_IP)) {
                    throw new InvalidArgumentException(\sprintf('Expected a valid IP address for host "%s".', $host));
                }
            }

            $resolveLists[$host] = $addresses;
            $options['resolve'][$host] = $addresses[0];
        }

        $maxRetries = (int) ($options['max_retries'] ?? $this->maxRetries);
        unset($options['max_retries']);

        if ($maxRetries <= 0) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        $options += $this->defaultBody;
        $rewindBody = self::createBodyRewinder($options);

        return new AsyncResponse($this->client, $method, $url, $options, function (ChunkInterface $chunk, AsyncContext $context) use ($method, $url, $options, $maxRetries, &$baseUris, $resolveLists, $rewindBody) {
            static $retryCount = 0;
            static $content = '';
            static $firstChunk;

            $exception = null;
            try {
                if ($context->getInfo('canceled') || $chunk->isTimeout() || null !== $chunk->getInformationalStatus()) {
                    yield $chunk;

                    return;
                }
            } catch (TransportExceptionInterface $exception) {
                // catch TransportExceptionInterface to send it to the strategy
            }
            if (null !== $exception) {
                for ($e = $exception; null !== $e && !$e instanceof BlockedHostException; $e = $e->getPrevious()) {
                }

                // a blocked host stays blocked
                if (null !== $e) {
                    yield from $this->passthru($context, $firstChunk, $content, $chunk);

                    return;
                }

                // always retry request that fail to resolve DNS
                if ('' !== $context->getInfo('primary_ip')) {
                    $shouldRetry = $this->strategy->shouldRetry($context, null, $exception);
                    if (null === $shouldRetry) {
                        throw new \LogicException(\sprintf('The "%s::shouldRetry()" method must not return null when called with an exception.', $this->strategy::class));
                    }

                    if (false === $shouldRetry) {
                        yield from $this->passthru($context, $firstChunk, $content, $chunk);

                        return;
                    }
                }
            } elseif ($chunk->isFirst()) {
                if (false === $shouldRetry = $this->strategy->shouldRetry($context, null, null)) {
                    yield from $this->passthru($context, $firstChunk, $content, $chunk);

                    return;
                }

                // Body is needed to decide
                if (null === $shouldRetry) {
                    $firstChunk = $chunk;
                    $content = '';

                    return;
                }
            } else {
                if (!$chunk->isLast()) {
                    $content .= $chunk->getContent();

                    return;
                }

                if (null === $shouldRetry = $this->strategy->shouldRetry($context, $content, null)) {
                    throw new \LogicException(\sprintf('The "%s::shouldRetry()" method must not return null when called with a body.', $this->strategy::class));
                }

                if (false === $shouldRetry) {
                    yield from $this->passthru($context, $firstChunk, $content, $chunk);

                    return;
                }
            }

            $replayable = $rewindBody();
            if (!$replayable || false === $this->retryBudget?->consume()->isAccepted()) {
                $reason = $replayable ? 'budget_exhausted' : 'body_not_replayable';
                $context->setInfo('retry_skipped_reason', $reason);
                $this->logger?->info('Skipping retry: {reason}.', ['reason' => $reason]);

                yield from $this->passthru($context, $firstChunk, $content, $chunk);

                return;
            }

            $context->getResponse()->cancel();

            $delay = $this->getDelayFromHeader($context->getHeaders()) ?? $this->strategy->getDelay($context, !$exception && $chunk->isLast() ? $content : null, $exception);
            ++$retryCount;
            $content = '';
            $firstChunk = null;

            $this->logger?->info('Try #{count} after {delay}ms'.($exception ? ': '.$exception->getMessage() : ', status code: '.$context->getStatusCode()), [
                'count' => $retryCount,
                'delay' => $delay,
            ]);

            $context->setInfo('retry_count', $retryCount);
            foreach ($resolveLists as $host => $addresses) {
                $options['resolve'][$host] = $addresses[$retryCount % \count($addresses)];
            }

            $context->replaceRequest($method, $url, self::shiftBaseUri($options, $baseUris));
            $context->pause($delay / 1000);

            if ($retryCount >= $maxRetries) {
                $context->passthru();
            }
        });
    }

    private function normalizeResolveHosts(array $resolve): array
    {
        if (!$this->resolveLists && !array_any($resolve, static fn ($ip) => \is_array($ip))) {
            return $resolve;
        }

        $normalized = [];
        foreach ($resolve as $host => $addresses) {
            $normalized[substr(self::parseUrl('http://'.$host)['authority'], 2)] = $addresses;
        }

        return $normalized;
    }

    private function getDelayFromHeader(array $headers): ?int
    {
        if (null !== $after = $headers['retry-after'][0] ?? null) {
            if (is_numeric($after)) {
                if (0 > $delay = $after * 1000) {
                    return null;
                }

                return $delay < \PHP_INT_MAX ? (int) $delay : \PHP_INT_MAX;
            }

            if (null !== $time = self::parseHttpDate($after)) {
                // on 32-bit PHP, a delay of more than 24 days doesn't fit in an integer of milliseconds
                return min(max(0, $time - time()) * 1000, \PHP_INT_MAX);
            }
        }

        return null;
    }

    /**
     * Returns a closure that rewinds the streams of the body, or that returns false when the body was already read and cannot be sent again.
     */
    private static function createBodyRewinder(array &$options): \Closure
    {
        $body = $options['body'] ?? '';
        $read = false;

        if ($body instanceof \Iterator && self::isOneShotIterator($body)) {
            $options['body'] = static function () use ($body, &$read) {
                $read = true;

                yield from $body;
            };
        } elseif ($body instanceof \Closure && !(new \ReflectionFunction($body))->isGenerator()) {
            $options['body'] = static function (int $size) use ($body, &$read) {
                $read = true;

                return $body($size);
            };
        }

        $streams = [];
        $collect = static function ($stream) use (&$streams): void {
            $streams[] = [$stream, ftell($stream), stream_get_meta_data($stream)['seekable']];
        };

        if (\is_array($body)) {
            ArrayBodyCaster::cast($body, $collect);
        } elseif (\is_resource($body)) {
            $collect($body);
        }

        return static function () use (&$read, $streams): bool {
            if ($read) {
                return false;
            }

            foreach ($streams as [$stream, $offset, $seekable]) {
                if (false === $offset || !$seekable && ftell($stream) !== $offset) {
                    return false;
                }
            }

            foreach ($streams as [$stream, $offset, $seekable]) {
                if ($seekable && 0 !== fseek($stream, $offset)) {
                    return false;
                }
            }

            return true;
        };
    }

    private function passthru(AsyncContext $context, ?ChunkInterface $firstChunk, string &$content, ChunkInterface $lastChunk): \Generator
    {
        $context->passthru();

        if (null !== $firstChunk) {
            yield $firstChunk;
        }

        if ('' !== $content) {
            $chunk = $context->createChunk($content);
            $content = '';

            yield $chunk;
        }

        yield $lastChunk;
    }

    private static function shiftBaseUri(array $options, array &$baseUris): array
    {
        if ($baseUris) {
            $baseUri = 1 < \count($baseUris) ? array_shift($baseUris) : current($baseUris);
            $options['base_uri'] = \is_array($baseUri) ? $baseUri[array_rand($baseUri)] : $baseUri;
        } elseif (\is_array($options['base_uri'] ?? null)) {
            unset($options['base_uri']);
        }

        return $options;
    }

    private static function isOneShotIterator(\Iterator $body): bool
    {
        if ($body instanceof \AppendIterator) {
            foreach ($body->getArrayIterator() as $part) {
                if (self::isOneShotIterator($part)) {
                    return true;
                }
            }

            return false;
        }

        if ($body instanceof \NoRewindIterator || $body instanceof \Generator || $body instanceof \SplHeap || $body instanceof \SplPriorityQueue) {
            return true;
        }

        if ($body instanceof \IteratorIterator) {
            return null !== ($inner = $body->getInnerIterator()) && self::isOneShotIterator($inner);
        }

        return $body instanceof \SplDoublyLinkedList && ($body->getIteratorMode() & \SplDoublyLinkedList::IT_MODE_DELETE);
    }
}
