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

use Symfony\Component\HttpClient\Chunk\DataChunk;
use Symfony\Component\HttpClient\Chunk\JsonLine;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Streams JSON Lines (newline-delimited JSON) responses one line at a time, as JsonLine chunks.
 *
 * Empty lines are streamed as regular chunks, because some servers send them to keep the connection open.
 *
 * @see https://jsonlines.org
 */
final class JsonLinesHttpClient implements HttpClientInterface, ResetInterface
{
    use AsyncDecoratorTrait;

    private bool $sendAccept = true;
    /** @var bool|\Closure|resource */
    private $buffer = false;
    private bool|int $traceContent = false;

    public function __construct(?HttpClientInterface $client = null)
    {
        $this->client = $client ?? HttpClient::create();
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $options += ['buffer' => $this->buffer];
        $options['extra'] = ($options['extra'] ?? []) + ['trace_content' => $this->traceContent];

        if ($this->sendAccept && !self::hasAcceptHeader($options['headers'] ?? [])) {
            $options['headers']['Accept'] = 'application/jsonl, application/x-ndjson';
        }

        $buffer = '';
        $number = 0;

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use (&$buffer, &$number) {
            if ($chunk->isTimeout() || null !== $chunk->getInformationalStatus() || $context->getInfo('canceled')) {
                yield $chunk;

                return;
            }

            if ($chunk->isFirst()) {
                $buffer = '';
                $number = 0;
                yield $chunk;

                return;
            }

            if ($chunk->isLast()) {
                if ('' !== trim($buffer, " \t\r\n")) {
                    yield new JsonLine($buffer, ++$number);
                } elseif ('' !== $buffer) {
                    yield new DataChunk(-1, $buffer);
                }

                $buffer = '';
                yield $chunk;

                return;
            }

            $data = $chunk->getContent();
            $offset = 0;

            while (false !== $end = strpos($data, "\n", $offset)) {
                $line = $buffer.substr($data, $offset, ++$end - $offset);
                $buffer = '';
                $offset = $end;
                ++$number;

                yield '' === trim($line, " \t\r\n") ? new DataChunk(-1, $line) : new JsonLine($line, $number);
            }

            $buffer .= substr($data, $offset);
        });
    }

    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);
        $clone->buffer = $options['buffer'] ?? $this->buffer;
        $clone->traceContent = $options['extra']['trace_content'] ?? $this->traceContent;
        $clone->sendAccept = $this->sendAccept && !self::hasAcceptHeader($options['headers'] ?? []);

        return $clone;
    }

    private static function hasAcceptHeader(array $headers): bool
    {
        foreach ($headers as $name => $value) {
            if (\is_int($name) && (\is_string($value) || $value instanceof \Stringable)) {
                $name = explode(':', (string) $value, 2)[0];
            }

            if (0 === strcasecmp((string) $name, 'Accept')) {
                return true;
            }
        }

        return false;
    }
}
