<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Response;

use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Component\HttpClient\InstrumentedHttpClient;
use Symfony\Component\HttpClient\Internal\RequestObservation;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @internal
 */
final class InstrumentedResponse implements ResponseInterface, StreamableInterface
{
    public function __construct(
        private InstrumentedHttpClient $client,
        private ResponseInterface $response,
        private ?RequestObservation $observation,
    ) {
    }

    public function getStatusCode(): int
    {
        try {
            return $this->response->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            $this->observation?->finish('failed', $this->response);

            throw $e;
        }
    }

    public function getHeaders(bool $throw = true): array
    {
        try {
            return $this->response->getHeaders($throw);
        } catch (TransportExceptionInterface $e) {
            $this->observation?->finish('failed', $this->response);

            throw $e;
        }
    }

    public function getContent(bool $throw = true): string
    {
        try {
            $content = $this->response->getContent($throw);
        } catch (TransportExceptionInterface $e) {
            $this->observation?->finish('failed', $this->response);

            throw $e;
        }

        $this->observation?->finish('completed', $this->response);

        return $content;
    }

    public function toArray(bool $throw = true): array
    {
        try {
            $data = $this->response->toArray($throw);
        } catch (TransportExceptionInterface $e) {
            $this->observation?->finish('failed', $this->response);

            throw $e;
        } catch (DecodingExceptionInterface $e) {
            $this->observation?->finish('completed', $this->response);

            throw $e;
        }

        $this->observation?->finish('completed', $this->response);

        return $data;
    }

    public function cancel(): void
    {
        $this->response->cancel();
        $this->observation?->finish('canceled', $this->response);
    }

    public function getInfo(?string $type = null): mixed
    {
        return $this->response->getInfo($type);
    }

    public function toStream(bool $throw = true)
    {
        if ($throw) {
            $this->getHeaders();
        }

        if ($this->response instanceof StreamableInterface) {
            $stream = $this->response->toStream(false);
            $wrapper = stream_get_meta_data($stream)['wrapper_data'] ?? null;
            if ($wrapper instanceof StreamWrapper) {
                $wrapper->bindResponse($this->client, $this);

                return $stream;
            }
        }

        return StreamWrapper::createResource($this, $this->client);
    }

    public static function stream(HttpClientInterface $client, iterable $responses, ?float $timeout): \Generator
    {
        $map = new \SplObjectStorage();
        $inner = [];
        foreach ($responses as $response) {
            if (!$response instanceof self) {
                throw new \TypeError(\sprintf('"%s::stream()" expects an iterable of InstrumentedResponse objects, "%s" given.', InstrumentedHttpClient::class, get_debug_type($response)));
            }

            $map[$response->response] = $response;
            $inner[] = $response->response;
        }

        foreach ($client->stream($inner, $timeout) as $response => $chunk) {
            $outer = $map[$response];
            try {
                if (!$chunk->isTimeout() && $chunk->isLast()) {
                    $outer->observation?->finish('completed', $response);
                }
            } catch (TransportExceptionInterface $e) {
                $outer->observation?->finish('failed', $response);
                if (!$chunk instanceof ErrorChunk) {
                    $chunk = new ErrorChunk($chunk->getOffset(), $e);
                }
            }

            if ($chunk instanceof ErrorChunk) {
                $chunk->didThrow(false);
            }

            yield $outer => $chunk;
        }
    }

    public function __destruct()
    {
        $this->observation?->finish('canceled', $this->response);
    }
}
