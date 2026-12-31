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

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Chunk\FirstChunk;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Internal\Canary;
use Symfony\Component\HttpClient\Internal\ClientState;
use Symfony\Component\HttpClient\Internal\Dechunker;
use Symfony\Component\HttpClient\Internal\NativeClientState;
use Symfony\Component\HttpClient\Internal\UrlRedactor;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
final class NativeResponse implements ResponseInterface, StreamableInterface
{
    use CommonResponseTrait;
    use TransportResponseTrait;

    private const MAX_PENDING_SIZE = 1048576;

    private \Closure $resolver;
    private ?\Closure $onProgress;
    private ?int $remaining = null;

    private ?Dechunker $dechunker;
    private Canary $countCanary;

    /**
     * @internal
     *
     * @param $context resource
     */
    public function __construct(
        private NativeClientState $multi,
        private $context,
        private string $url,
        array $options,
        array &$info,
        callable $resolver,
        ?callable $onProgress,
        ?LoggerInterface $logger,
    ) {
        $this->id = $id = (int) $context;
        $this->logger = $logger;
        $this->timeout = $options['timeout'];
        $this->info = &$info;
        $this->resolver = $resolver(...);
        $this->onProgress = $onProgress ? $onProgress(...) : null;
        $this->inflate = !isset($options['normalized_headers']['accept-encoding']);
        $this->shouldBuffer = $options['buffer'] ?? true;
        $this->maxResponseSize = $options['max_response_size'] ?? null;
        $this->dechunker = new Dechunker();

        $info['original_url'] = implode('', $info['url']);
        $info['user_data'] = $options['user_data'];
        $info['max_duration'] = $options['max_duration'];
        $info['max_connect_duration'] = $options['max_connect_duration'];
        ++$multi->responseCount;
        // Decorators can call __destruct() before PHP does, so the count is decremented when the response is freed
        $this->countCanary = new Canary(static function () use ($multi) {
            // Clear the DNS cache when all requests completed
            if (0 >= --$multi->responseCount) {
                $multi->responseCount = 0;
                $multi->dnsCache = [];
            }
        });

        $this->initializer = static fn (self $response) => null === $response->remaining;

        $pauseExpiry = &$this->pauseExpiry;
        $info['pause_handler'] = static function (float $duration) use (&$pauseExpiry) {
            $pauseExpiry = 0 < $duration ? hrtime(true) / 1E9 + $duration : min($pauseExpiry, hrtime(true) / 1E9);
        };

        $this->canary = new Canary(static function () use ($multi, $id) {
            if (null !== ($host = $multi->openHandles[$id][6] ?? null) && isset($multi->hosts[$host]) && 0 >= --$multi->hosts[$host]) {
                unset($multi->hosts[$host]);
            }
            unset($multi->openHandles[$id], $multi->handlesActivity[$id], $multi->streamingResponses[$id]);
        });
    }

    public function getInfo(?string $type = null): mixed
    {
        if (!$info = $this->finalInfo) {
            $info = $this->info;
            $info['url'] = implode('', $info['url']);
            unset($info['size_body'], $info['request_header']);

            if (null === $this->dechunker) {
                $this->finalInfo = $info;
            }
        }

        return null !== $type ? $info[$type] ?? null : $info;
    }

    public function __destruct()
    {
        $this->doDestruct();
    }

    private function open(): void
    {
        $url = $this->url;

        $previous = set_error_handler(function ($type, $msg, $file, $line) use (&$url, &$previous) {
            // Only the warnings and notices of the native calls below and of the DNS lookup are connection failures
            if (!((\E_WARNING | \E_NOTICE) & $type) || !\in_array($file, [__FILE__, \dirname(__DIR__).\DIRECTORY_SEPARATOR.'HttpClientTrait.php'], true)) {
                return $previous ? $previous($type, $msg, $file, $line) : false;
            }

            if (\E_NOTICE !== $type || 'fopen(): Content-type not specified assuming application/x-www-form-urlencoded' !== $msg) {
                throw new TransportException(str_replace([$url, htmlspecialchars($url, \ENT_COMPAT)], UrlRedactor::redact($url), $msg));
            }

            $this->logger?->info(\sprintf('%s for "%s".', $msg, UrlRedactor::redact($url ?? $this->url)));
        });

        try {
            $this->info['start_time'] = microtime(true);

            [$resolver, $url] = ($this->resolver)($this->multi);

            if ($this->maxDurationExpiry) {
                stream_context_set_option($this->context, 'http', 'timeout', max(0.001, min(stream_context_get_options($this->context)['http']['timeout'], $this->maxDurationExpiry - hrtime(true) / 1E9)));
            }

            while (true) {
                $context = stream_context_get_options($this->context);

                if ($proxy = $context['http']['proxy'] ?? null) {
                    $this->info['debug'] .= "* Establish HTTP proxy tunnel to {$proxy}\n";
                    $this->info['request_header'] = $url;
                } else {
                    $this->info['debug'] .= "*   Trying {$this->info['primary_ip']}...\n";
                    $this->info['request_header'] = $this->info['url']['path'].$this->info['url']['query'];
                }

                $this->info['request_header'] = \sprintf("> %s %s HTTP/%s \r\n", $context['http']['method'], $this->info['request_header'], $context['http']['protocol_version']);
                $this->info['request_header'] .= implode("\r\n", $context['http']['header'])."\r\n\r\n";

                if (\array_key_exists('peer_name', $context['ssl']) && null === $context['ssl']['peer_name']) {
                    unset($context['ssl']['peer_name']);
                    $this->context = stream_context_create([], ['options' => $context] + stream_context_get_params($this->context));
                }

                // Send request and follow redirects when needed
                if (!$this->handle = $h = fopen($url, 'r', false, $this->context)) {
                    throw new TransportException(\sprintf('Connection could not be established for "%s".', UrlRedactor::redact(implode('', $this->info['url']))));
                }

                self::addResponseHeaders(stream_get_meta_data($h)['wrapper_data'], $this->info, $this->headers, $this->info['debug']);

                // fopen() skips one informational response at most
                while (100 <= $this->info['http_code'] && 200 > $this->info['http_code'] && 101 !== $this->info['http_code']) {
                    $responseHeaders = [];
                    while (false !== ($line = fgets($h)) && '' !== $line = rtrim($line, "\r\n")) {
                        $responseHeaders[] = $line;
                    }

                    if (!$responseHeaders) {
                        break;
                    }

                    self::addResponseHeaders($responseHeaders, $this->info, $this->headers, $this->info['debug']);
                }

                $meta = stream_get_meta_data($h);

                // fopen() doesn't fail when the connection closes or times out before the end of the headers
                if ($meta['eof']) {
                    throw new TransportException(\sprintf('Connection closed before the end of the response headers for "%s".', UrlRedactor::redact(implode('', $this->info['url']))));
                }

                if ($meta['timed_out']) {
                    throw new TransportException(\sprintf('Idle timeout reached for "%s".', UrlRedactor::redact(implode('', $this->info['url']))));
                }

                $url = $resolver($this->multi, $this->headers['location'][0] ?? null, $this->context);

                if (null === $url) {
                    break;
                }

                $this->logger?->info(\sprintf('Redirecting: "%s %s"', $this->info['http_code'], UrlRedactor::redact($url ?? $this->url)));
            }
        } catch (\Throwable $e) {
            $this->close();
            $this->multi->handlesActivity[$this->id][] = null;
            $this->multi->handlesActivity[$this->id][] = $e;

            return;
        } finally {
            $this->info['pretransfer_time'] = $this->info['total_time'] = microtime(true) - $this->info['start_time'];
            restore_error_handler();
        }

        if (isset($context['ssl']['capture_peer_cert_chain']) && isset(($context = stream_context_get_options($this->context))['ssl']['peer_certificate_chain'])) {
            $this->info['peer_certificate_chain'] = $context['ssl']['peer_certificate_chain'];
        }

        stream_set_blocking($h, false);
        unset($this->context, $this->resolver);

        if ('HEAD' === $context['http']['method'] || \in_array($this->info['http_code'], [204, 304], true)) {
            $this->remaining = 0;
        } elseif ('chunked' === strtolower($this->headers['transfer-encoding'][0] ?? '')) {
            // Transfer-Encoding overrides Content-Length, see RFC 9112 section 6.3
            $this->remaining = -1;
        } elseif (isset($this->headers['content-length'])) {
            $this->remaining = (int) $this->headers['content-length'][0];
        } else {
            $this->remaining = -2;
        }

        $this->multi->handlesActivity[$this->id] = [new FirstChunk()];

        $host = parse_url($this->info['redirect_url'] ?? $this->url, \PHP_URL_HOST);
        $this->multi->lastTimeout = null;
        $this->multi->openHandles[$this->id] = [&$this->pauseExpiry, $h, -1 === $this->remaining ? $this->dechunker : null, $this->onProgress, &$this->remaining, &$this->info, $host, &$this->pendingSize];
        $this->multi->hosts[$host] = 1 + ($this->multi->hosts[$host] ?? 0);
    }

    private function close(): void
    {
        $this->canary->cancel();
        $this->handle = $this->dechunker = $this->inflate = $this->onProgress = null;
        $this->pendingSize = 0;
    }

    private static function schedule(self $response, array &$runningResponses): void
    {
        if (!isset($runningResponses[$i = $response->multi->id])) {
            $runningResponses[$i] = [$response->multi, []];
        }

        $runningResponses[$i][1][$response->id] = $response;

        if (null === $response->dechunker) {
            // Response already completed
            $response->multi->handlesActivity[$response->id][] = null;
            $response->multi->handlesActivity[$response->id][] = null !== $response->info['error'] ? new TransportException($response->info['error']) : null;
        }
    }

    /**
     * @param NativeClientState $multi
     */
    private static function perform(ClientState $multi, ?array $responses = null): void
    {
        if (null !== $responses && (\count($responses) !== \count($multi->streamingResponses) || (1 === \count($responses) ? !isset($multi->streamingResponses[array_key_first($responses)]) : array_diff_key($responses, $multi->streamingResponses)))) {
            $multi->streamingResponses = array_fill_keys(array_keys($responses), true);
        }

        foreach ($multi->openHandles as $i => [$pauseExpiry, $h, $dechunker, $onProgress]) {
            if (null === $h) {
                continue;
            }

            if ($pauseExpiry && hrtime(true) / 1E9 < $pauseExpiry) {
                continue;
            }

            $hasActivity = false;
            $remaining = &$multi->openHandles[$i][4];
            $info = &$multi->openHandles[$i][5];
            $pendingSize = &$multi->openHandles[$i][7];
            $e = null;

            // Read incoming buffer and dechunk it when needed
            try {
                if ($remaining && ($pendingSize < self::MAX_PENDING_SIZE || !isset($multi->streamingResponses[$i])) && '' !== $data = (string) fread($h, 0 > $remaining ? 16372 : min(16372, $remaining))) {
                    $hasActivity = true;
                    $multi->sleep = false;

                    if (-1 !== $remaining) {
                        $remaining -= \strlen($data);
                    } else {
                        $data = $dechunker->dechunk($data);
                    }

                    if ('' !== $data) {
                        $multi->handlesActivity[$i][] = $data;
                        $pendingSize += \strlen($data);
                    }
                }
            } catch (\Throwable $e) {
                $hasActivity = $onProgress = false;
            }

            if (!$hasActivity && $onProgress) {
                try {
                    // Notify the progress callback so that it can e.g. cancel
                    // the request if the stream is inactive for too long
                    $info['total_time'] = microtime(true) - $info['start_time'];
                    $onProgress();
                } catch (\Throwable $e) {
                    // no-op
                }
            }

            if (null !== $e || !$remaining || feof($h)) {
                // Stream completed
                $info['total_time'] = microtime(true) - $info['start_time'];
                $info['starttransfer_time'] = $info['starttransfer_time'] ?: $info['total_time'];

                if ($onProgress && ($hasActivity || $remaining)) {
                    try {
                        $onProgress(-1);
                    } catch (\Throwable $e) {
                        // no-op
                    }
                }

                if (null === $e) {
                    if (0 < $remaining) {
                        $e = new TransportException(\sprintf('Transfer closed with %s bytes remaining to read.', $remaining));
                    } elseif (-1 === $remaining && !$dechunker->isFinished()) {
                        $e = new TransportException('Transfer closed with outstanding data remaining from chunked response.');
                    } else {
                        $info['trailers'] = -1 === $remaining ? $dechunker->getTrailers() : [];
                    }
                }

                $multi->handlesActivity[$i][] = null;
                $multi->handlesActivity[$i][] = $e;
                if (null !== ($host = $multi->openHandles[$i][6] ?? null) && isset($multi->hosts[$host]) && 0 >= --$multi->hosts[$host]) {
                    unset($multi->hosts[$host]);
                }
                unset($multi->openHandles[$i]);
                $multi->sleep = false;
            }
        }

        if (null === $responses) {
            return;
        }

        $maxHosts = $multi->maxHostConnections;

        foreach ($responses as $i => $response) {
            if (null !== $response->remaining || null === $response->dechunker) {
                continue;
            }

            if ($maxHosts && $response->pauseExpiry <= hrtime(true) / 1E9 && $maxHosts > ($multi->hosts[parse_url($response->url, \PHP_URL_HOST)] ?? 0)) {
                // Open the next pending request - this is a blocking operation so we do only one of them
                $response->open();
                $multi->sleep = false;
                self::perform($multi);
                $maxHosts = 0;
            } else {
                // Create empty open handles to tell we still have pending requests
                $multi->openHandles[$i] = [&$response->pauseExpiry, null, null, null];
            }
        }
    }

    /**
     * @param NativeClientState $multi
     */
    private static function select(ClientState $multi, float $timeout): int
    {
        if (!$multi->sleep = !$multi->sleep) {
            return -1;
        }

        $_ = $handles = [];
        $now = null;

        foreach ($multi->openHandles as $i => [$pauseExpiry, $h]) {
            if ($pauseExpiry && ($now ??= hrtime(true) / 1E9) < $pauseExpiry) {
                $timeout = min($timeout, $pauseExpiry - $now);
            } elseif (null !== $h && ($multi->openHandles[$i][7] < self::MAX_PENDING_SIZE || !isset($multi->streamingResponses[$i]))) {
                $handles[] = $h;
            }
        }

        if (!$handles) {
            usleep((int) (1E6 * $timeout));

            return 0;
        }

        return stream_select($handles, $_, $_, (int) $timeout, (int) (1E6 * ($timeout - (int) $timeout)));
    }
}
