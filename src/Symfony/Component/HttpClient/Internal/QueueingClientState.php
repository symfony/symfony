<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Internal;

use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Component\HttpClient\Chunk\LastChunk;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\QueuedResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * @internal
 */
final class QueueingClientState
{
    /** @var \WeakMap<QueuedResponse, true> */
    private \WeakMap $active;

    /**
     * Incremented when a response may have been read, started, canceled or completed, so that running streams notice it.
     */
    private int $version = 0;

    public function __construct(private int $maxConcurrentRequests)
    {
        $this->active = new \WeakMap();
    }

    public function add(QueuedResponse $response): void
    {
        if (\count($this->active) >= $this->maxConcurrentRequests) {
            return;
        }

        $this->active[$response] = true;

        try {
            $response->start();
        } catch (\Throwable $e) {
            $response->fail($e);

            throw $e;
        }
    }

    public function release(QueuedResponse $response): void
    {
        unset($this->active[$response]);
        ++$this->version;
    }

    /**
     * Streams the requested responses, and the other active ones too when their slots are needed.
     *
     * The decorated clients decide when active responses are idle, because only they know about paused and retried requests.
     * A request that waits for a slot is idle when all active responses are, unless its own "timeout" is longer.
     * An explicit $timeout applies to the requested responses, whether they wait for a slot or not.
     *
     * @param iterable<QueuedResponse> $responses
     *
     * @return \Generator<QueuedResponse, ChunkInterface>
     */
    public function stream(iterable $responses, ?float $timeout): \Generator
    {
        $requested = $completed = [];
        $waiting = new \SplQueue();

        foreach ($responses as $response) {
            if (isset($requested[$id = spl_object_id($response)])) {
                continue;
            }

            $requested[$id] = $response;

            if ($response->isComplete()) {
                $completed[$id] = $response->getInfo('canceled');
            } elseif (null === $response->getResponse()) {
                $waiting->enqueue($response);
            }
        }

        unset($responses, $response);
        $maxIdleTime = null === $timeout || '-0' === (string) $timeout ? null : abs($timeout);
        $version = null;

        while (true) {
            if ($version !== $this->version) {
                // Yield the chunks that were received while reading other responses
                $version = $this->version;

                foreach ($requested as $id => $response) {
                    while (null !== $chunk = $response->shift()) {
                        unset($completed[$id]);

                        if (self::isTerminal($chunk)) {
                            unset($requested[$id]);
                        }

                        yield $response => $chunk;
                    }

                    if (!$response->isComplete() || !isset($requested[$id])) {
                        continue;
                    }

                    unset($requested[$id]);

                    if (($completed[$id] ?? null) === $response->getInfo('canceled')) {
                        $error = $response->getInfo('error');
                        yield $response => null !== $error ? new ErrorChunk($response->getOffset(), new TransportException($error)) : new LastChunk($response->getOffset());
                    }
                }

                unset($response, $chunk);
                $idle = [];
                $lastActivity = hrtime(true) / 1E9;

                continue;
            }

            while (!$waiting->isEmpty()) {
                $response = $waiting->bottom();
                $id = spl_object_id($response);

                if (isset($requested[$id]) && !isset($this->active[$response]) && !$response->isComplete()) {
                    if (\count($this->active) >= $this->maxConcurrentRequests) {
                        break;
                    }

                    try {
                        ++$this->version;
                        ++$version;
                        $this->add($response);
                    } catch (\Throwable $e) {
                        ++$version;
                        unset($requested[$id]);
                        yield $response => new ErrorChunk($response->getOffset(), $e);
                    }

                    $idle = [];
                    $lastActivity = hrtime(true) / 1E9;
                }

                $waiting->dequeue();
            }

            unset($response);

            if (!$requested) {
                return;
            }

            if ($version !== $this->version) {
                continue;
            }

            $isWaiting = !$waiting->isEmpty();
            $polled = [[], []];

            foreach ($this->active as $response => $_) {
                $isRequested = isset($requested[spl_object_id($response)]);

                if (($isWaiting || $isRequested) && null !== $response->getResponse()) {
                    $polled[$isRequested ? 0 : 1][] = $response;
                }
            }

            $groups = $map = $timeouts = [];

            foreach (array_merge(...$polled) as $response) {
                $id = spl_object_id($response);
                $inner = $response->getResponse();
                $client = $response->getClient();
                $groups[spl_object_id($client)] ??= [$client, []];
                $groups[spl_object_id($client)][1][$id] = $inner;
                $map[spl_object_id($inner)] = \WeakReference::create($response);
                $timeouts[$id] = $response->getTimeout();
            }

            unset($response, $polled);

            if (!$groups) {
                throw new TransportException('Cannot read a queued response while another request is being started.');
            }

            $isAlone = 1 === \count($groups);
            // Used when responses cannot be waited for with a single blocking call
            $pollDuration = max(0.001, 0.01 / \count($groups));
            // The idle timers of the decorated clients start when they are polled, slightly after $lastActivity
            $timerDelay = 2 * $pollDuration * \count($groups);
            $hasActivity = false;

            foreach ($groups as [$client, $innerResponses]) {
                $now = hrtime(true) / 1E9;
                $idleTime = $now - $lastActivity;
                $pollUntil = $now + $pollDuration;
                $isFinal = true;

                if ($isAlone && !$isWaiting) {
                    $wait = $timeout;
                    $pollUntil = \INF;
                } elseif (null !== $maxIdleTime) {
                    $wait = max(0.0, $maxIdleTime - $idleTime);
                    $pollUntil = 0;

                    if (!$isAlone && $pollDuration < $wait) {
                        $wait = $pollDuration;
                        $isFinal = false;
                    }
                } elseif ($isAlone && !$idle) {
                    $wait = null;
                    $pollUntil = \INF;
                } elseif ($late = array_filter($innerResponses, static fn ($id) => !isset($idle[$id]) && $timeouts[$id] + $timerDelay <= $idleTime, \ARRAY_FILTER_USE_KEY)) {
                    // Resume the idle timers of the decorated client to let it confirm the timeouts that are reached
                    $innerResponses = $late;
                    $wait = -0.0;
                    $pollUntil = 0;
                } else {
                    $wait = $pollDuration;
                    $isFinal = false;
                }

                foreach ($client->stream($innerResponses, $wait) as $inner => $chunk) {
                    $isTerminal = self::isTerminal($chunk);

                    if (null === ($response = $map[spl_object_id($inner)]->get()) || $response->isComplete()) {
                        // Destructed or canceled while the decorated client was streaming
                        unset($response);

                        continue 3;
                    }

                    $id = spl_object_id($response);
                    $isRequested = isset($requested[$id]);
                    $activeCount = \count($this->active);

                    if ($isTerminal || null !== $chunk->getError()) {
                        unset($innerResponses[$id]);
                    }

                    if (null !== $chunk->getError() && !$isTerminal) {
                        if (!$isFinal) {
                            continue;
                        }

                        $idle[$id] = true;

                        if ($isRequested) {
                            unset($requested[$id]);
                            yield $response => $chunk;
                        }

                        unset($response);

                        if ($version !== $this->version || ($isWaiting && $activeCount !== \count($this->active))) {
                            continue 3;
                        }

                        if ($isWaiting && null === $wait) {
                            continue 2;
                        }

                        continue;
                    }

                    $idle = [];

                    if (!$isTerminal && $chunk->isFirst()) {
                        $inner->getStatusCode();
                    }

                    if ($isTerminal) {
                        $response->complete();
                        $this->release($response);
                        ++$version;
                    }

                    if ($isRequested) {
                        if ($isTerminal) {
                            unset($requested[$id]);
                        }

                        yield $response => $chunk;
                    } else {
                        $response->push($chunk);
                        ++$this->version;
                        ++$version;
                    }

                    unset($response);

                    if ($isRequested || null === $maxIdleTime) {
                        $hasActivity = true;
                        $lastActivity = hrtime(true) / 1E9;
                    }

                    if ($version !== $this->version || ($isWaiting && $activeCount !== \count($this->active))) {
                        continue 3;
                    }

                    if ($pollUntil <= hrtime(true) / 1E9) {
                        continue 2;
                    }
                }

                // No last chunk is yielded for responses that are canceled while the decorated client streams them
                foreach ($innerResponses as $inner) {
                    if (($response = $map[spl_object_id($inner)]->get()) && !$response->isComplete()) {
                        $response->complete();
                        $this->release($response);
                    }
                }

                unset($response);
            }

            if ($version !== $this->version || ($isWaiting && \count($this->active) < $this->maxConcurrentRequests)) {
                continue;
            }

            $idleTime = hrtime(true) / 1E9 - $lastActivity;

            if (null === $maxIdleTime ? !$isWaiting || !$this->isIdle($idle) : $hasActivity || $idleTime < $maxIdleTime) {
                continue;
            }

            foreach ($requested as $id => $response) {
                if (null === $maxIdleTime && $response->getTimeout() > $idleTime) {
                    continue;
                }

                unset($requested[$id]);
                yield $response => new ErrorChunk($response->getOffset(), \sprintf(null === $response->getResponse() ? 'Idle timeout reached for "%s" before the request was sent.' : 'Idle timeout reached for "%s".', UrlRedactor::redact($response->getInfo('url'))));

                if ($version !== $this->version) {
                    continue 2;
                }
            }
        }
    }

    /**
     * @param array<int, true> $idle The object ids of the responses that reached their idle timeouts
     */
    private function isIdle(array $idle): bool
    {
        foreach ($this->active as $response => $_) {
            if (null !== $response->getResponse() && !isset($idle[spl_object_id($response)])) {
                return false;
            }
        }

        return true;
    }

    private static function isTerminal(ChunkInterface $chunk): bool
    {
        if (null === $chunk->getError()) {
            return $chunk->isLast();
        }

        try {
            return !$chunk->isTimeout();
        } catch (TransportExceptionInterface) {
            return true;
        }
    }
}
