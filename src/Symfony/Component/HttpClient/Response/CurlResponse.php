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
use Symfony\Component\HttpClient\Chunk\InformationalChunk;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Internal\Canary;
use Symfony\Component\HttpClient\Internal\ClientState;
use Symfony\Component\HttpClient\Internal\CurlClientState;
use Symfony\Component\HttpClient\Internal\UrlRedactor;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
final class CurlResponse implements ResponseInterface, StreamableInterface
{
    use CommonResponseTrait {
        getContent as private doGetContent;
    }
    use TransportResponseTrait;

    private const MAX_PENDING_SIZE = 1048576;

    /**
     * @var resource|null
     */
    private $debugBuffer;

    /**
     * @internal
     */
    public function __construct(
        private CurlClientState $multi,
        \CurlHandle|string $ch,
        ?array $options = null,
        ?LoggerInterface $logger = null,
        string $method = 'GET',
        ?callable $resolveRedirect = null,
        ?int $curlVersion = null,
        ?string $originalUrl = null,
        private ?string $ntlmOriginKey = null,
    ) {
        if ($ch instanceof \CurlHandle) {
            $this->handle = $ch;
            $this->debugBuffer = fopen('php://temp', 'w+');
            if (0x074000 === $curlVersion) {
                fwrite($this->debugBuffer, 'Due to a bug in curl 7.64.0, the debug log is disabled; use another version to work around the issue.');
            } elseif (curl_setopt($ch, \CURLOPT_STDERR, $this->debugBuffer)) {
                curl_setopt($ch, \CURLOPT_VERBOSE, true);
            } else {
                $this->debugBuffer = null;
            }
        } else {
            $this->info['url'] = $ch;
            $ch = $this->handle;
        }

        $this->id = $id = (int) $ch;
        $this->logger = $logger;
        $this->shouldBuffer = $options['buffer'] ?? true;
        $this->maxResponseSize = $options['max_response_size'] ?? null;
        $this->timeout = $options['timeout'] ?? null;
        $this->info['http_method'] = $method;
        $this->info['user_data'] = $options['user_data'] ?? null;
        $this->info['max_duration'] = $options['max_duration'] ?? null;
        $this->info['max_connect_duration'] = $options['max_connect_duration'] ?? null;
        $this->info['start_time'] ??= microtime(true);
        $this->info['original_url'] = $originalUrl ?? $this->info['url'] ?? curl_getinfo($ch, \CURLINFO_EFFECTIVE_URL);
        $info = &$this->info;
        $headers = &$this->headers;
        $trailers = &$this->trailers;
        $debugBuffer = $this->debugBuffer;
        $pendingSize = &$this->pendingSize;

        if (!$info['response_headers']) {
            // Used to keep track of what we're waiting for
            curl_setopt($ch, \CURLOPT_PRIVATE, \in_array($method, ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'], true) && 1.0 < (float) ($options['http_version'] ?? 1.1) ? 'H2' : 'H0'); // H = headers + retry counter
        }

        curl_setopt($ch, \CURLOPT_HEADERFUNCTION, static function ($ch, string $data) use (&$info, &$headers, &$trailers, $options, $multi, $id, &$location, $resolveRedirect, $logger): int {
            return self::parseHeaderLine($ch, $data, $info, $headers, $trailers, $options, $multi, $id, $location, $resolveRedirect, $logger);
        });

        if (null === $options) {
            // Pushed response: buffer until requested
            curl_setopt($ch, \CURLOPT_WRITEFUNCTION, static function ($ch, string $data) use ($multi, $id, &$pendingSize): int {
                $multi->handlesActivity[$id][] = $data;
                $pendingSize += \strlen($data);
                curl_pause($ch, \CURLPAUSE_RECV);

                return \strlen($data);
            });

            return;
        }

        $execCounter = $multi->execCounter;
        $pauseExpiry = &$this->pauseExpiry;
        $this->info['pause_handler'] = static function (float $duration) use ($ch, $multi, $execCounter, &$pauseExpiry) {
            if (0 < $duration) {
                if ($execCounter === $multi->execCounter) {
                    curl_multi_remove_handle($multi->handle, $ch);
                }

                $lastExpiry = end($multi->pauseExpiries);
                $multi->pauseExpiries[(int) $ch] = $pauseExpiry = $duration += hrtime(true) / 1E9;
                if (false !== $lastExpiry && $lastExpiry > $duration) {
                    asort($multi->pauseExpiries);
                }
                curl_pause($ch, \CURLPAUSE_ALL);
            } else {
                $pauseExpiry = min($pauseExpiry, hrtime(true) / 1E9);
                unset($multi->pauseExpiries[(int) $ch]);
                curl_pause($ch, isset($multi->pausedHandles[(int) $ch]) ? \CURLPAUSE_RECV : \CURLPAUSE_CONT);
                curl_multi_add_handle($multi->handle, $ch);
            }
        };

        $this->inflate = !isset($options['normalized_headers']['accept-encoding']);
        curl_pause($ch, \CURLPAUSE_CONT);

        if ($onProgress = $options['on_progress']) {
            $url = isset($info['url']) ? ['url' => $info['url']] : [];
            curl_setopt($ch, \CURLOPT_NOPROGRESS, false);
            curl_setopt($ch, \CURLOPT_PROGRESSFUNCTION, static function ($ch, $dlSize, $dlNow) use ($onProgress, &$info, $url, $multi, $debugBuffer) {
                try {
                    $info['debug'] ??= '';
                    if (\is_resource($debugBuffer)) {
                        rewind($debugBuffer);
                        if (fstat($debugBuffer)['size']) {
                            $info['debug'] .= stream_get_contents($debugBuffer);
                            rewind($debugBuffer);
                            ftruncate($debugBuffer, 0);
                        }
                    }
                    $onProgress($dlNow, $dlSize, $url + curl_getinfo($ch) + $info);
                } catch (\Throwable $e) {
                    $multi->handlesActivity[(int) $ch][] = null;
                    $multi->handlesActivity[(int) $ch][] = $e;

                    return 1; // Abort the request
                }

                return null;
            });
        }

        $checkProtocol = true;
        curl_setopt($ch, \CURLOPT_WRITEFUNCTION, static function ($ch, string $data) use ($multi, $id, &$checkProtocol, &$pendingSize): int {
            if ($checkProtocol) {
                $waitFor = curl_getinfo($ch, \CURLINFO_PRIVATE);
                if ('A' === $waitFor[0]) {
                    $multi->handlesActivity[$id][] = new FirstChunk();
                    curl_setopt($ch, \CURLOPT_PRIVATE, 'C'.$waitFor[1]);
                } elseif ('H' === $waitFor[0]) {
                    $multi->handlesActivity[$id][] = null;
                    $multi->handlesActivity[$id][] = new TransportException(\sprintf('Unsupported protocol for "%s"', UrlRedactor::redact(curl_getinfo($ch, \CURLINFO_EFFECTIVE_URL))));

                    return 0;
                }

                $checkProtocol = false;
            }

            if ($pendingSize >= self::MAX_PENDING_SIZE && isset($multi->streamingResponses[$id])) {
                $multi->pausedHandles[$id] = $ch;

                return \CURL_WRITEFUNC_PAUSE;
            }

            $multi->handlesActivity[$id][] = $data;
            $pendingSize += \strlen($data);

            return \strlen($data);
        });

        $this->initializer = static function (self $response) {
            $waitFor = curl_getinfo($response->handle, \CURLINFO_PRIVATE);

            return 'H' === $waitFor[0] || 'A' === $waitFor[0];
        };

        // Schedule the request in a non-blocking way
        $multi->lastTimeout = null;
        $multi->openHandles[$id] = [$ch, $options];
        curl_multi_add_handle($multi->handle, $ch);

        // Decorators call __destruct() on responses that can still be read (e.g. through toStream()), so the canary closes the debug buffer
        $this->canary = new Canary(static function () use ($ch, $multi, $id, &$info, $debugBuffer) {
            unset($multi->pauseExpiries[$id], $multi->pausedHandles[$id], $multi->openHandles[$id], $multi->handlesActivity[$id], $multi->streamingResponses[$id]);
            curl_setopt($ch, \CURLOPT_PRIVATE, '_0');
            $multi->handlesToRemove[$id] = $ch;

            if (!$multi->performing) {
                // Removing an unfinished handle calls the progress function one last time
                self::removeHandles($multi);
            }

            if (\is_resource($debugBuffer)) {
                rewind($debugBuffer);
                $info['debug'] = ($info['debug'] ?? '').stream_get_contents($debugBuffer);
                self::closeDebugBuffer($ch, $debugBuffer);
            }
        });
    }

    public function getInfo(?string $type = null): mixed
    {
        if (!$info = $this->finalInfo) {
            $info = array_merge($this->info, curl_getinfo($this->handle));
            $info['redirect_url'] = $this->info['redirect_url'] ?? null;

            // workaround curl not subtracting the time offset for pushed responses
            if (isset($this->info['url']) && $info['start_time'] / 1000 < $info['total_time']) {
                $info['total_time'] -= $info['starttransfer_time'] ?: $info['total_time'];
                $info['starttransfer_time'] = 0.0;
            }

            $info['debug'] ??= '';
            if (\is_resource($this->debugBuffer)) {
                rewind($this->debugBuffer);
                if (fstat($this->debugBuffer)['size']) {
                    $info['debug'] .= stream_get_contents($this->debugBuffer);
                    rewind($this->debugBuffer);
                    ftruncate($this->debugBuffer, 0);
                }
            }
            $this->info = array_merge($this->info, $info);
            $waitFor = curl_getinfo($this->handle, \CURLINFO_PRIVATE);

            if ('H' !== $waitFor[0] && 'A' !== $waitFor[0] && 'C' !== $waitFor[0]) {
                curl_setopt($this->handle, \CURLOPT_VERBOSE, false);
                $this->finalInfo = $info;
            }
        }

        return null !== $type ? $info[$type] ?? null : $info;
    }

    public function getContent(bool $throw = true): string
    {
        $performing = $this->multi->performing;
        $this->multi->performing = $performing || '_0' === curl_getinfo($this->handle, \CURLINFO_PRIVATE);

        try {
            return $this->doGetContent($throw);
        } finally {
            $this->multi->performing = $performing;

            if (!$performing) {
                self::removeHandles($this->multi);
            }
        }
    }

    public function __destruct()
    {
        try {
            if (null !== $this->timeout) { // null on unused pushed responses
                $this->doDestruct();
            }
        } finally {
            if ($this->handle instanceof \CurlHandle) {
                curl_setopt($this->handle, \CURLOPT_VERBOSE, false);
            }
        }

        // Unused pushed responses have no canary to close their debug buffer
        if (!isset($this->canary) && \is_resource($this->debugBuffer)) {
            self::closeDebugBuffer($this->handle, $this->debugBuffer);
        }
    }

    /**
     * @param resource $debugBuffer
     */
    private static function closeDebugBuffer(\CurlHandle $ch, $debugBuffer): void
    {
        curl_setopt($ch, \CURLOPT_VERBOSE, false);
        curl_setopt($ch, \CURLOPT_STDERR, null);
        fclose($debugBuffer);
    }

    private static function schedule(self $response, array &$runningResponses): void
    {
        if (isset($runningResponses[$i = (int) $response->multi->handle])) {
            $runningResponses[$i][1][$response->id] = $response;
        } else {
            $runningResponses[$i] = [$response->multi, [$response->id => $response]];
        }

        if ('_0' === curl_getinfo($response->handle, \CURLINFO_PRIVATE)) {
            // Response already completed
            $response->multi->handlesActivity[$response->id][] = null;
            $response->multi->handlesActivity[$response->id][] = null !== $response->info['error'] ? new TransportException($response->info['error']) : null;
        }
    }

    /**
     * @param CurlClientState $multi
     */
    private static function perform(ClientState $multi, ?array $responses = null): void
    {
        if ($multi->performing) {
            if ($responses) {
                $response = $responses[array_key_first($responses)];
                $multi->handlesActivity[(int) $response->handle][] = null;
                $multi->handlesActivity[(int) $response->handle][] = new TransportException(\sprintf('Userland callback cannot use the client nor the response while processing "%s".', UrlRedactor::redact(curl_getinfo($response->handle, \CURLINFO_EFFECTIVE_URL))));
            }

            return;
        }

        try {
            $multi->performing = true;
            $responses ??= [];
            // Pausing unread responses can block queued requests when every connection is busy.
            if (\count($responses) !== \count($multi->streamingResponses) || (1 === \count($responses) ? !isset($multi->streamingResponses[array_key_first($responses)]) : array_diff_key($responses, $multi->streamingResponses))) {
                $multi->streamingResponses = array_fill_keys(array_keys($responses), true);
            }

            foreach ($multi->pausedHandles as $id => $ch) {
                if ((!($multi->handlesActivity[$id] ?? []) || !isset($multi->streamingResponses[$id])) && !isset($multi->pauseExpiries[$id])) {
                    unset($multi->pausedHandles[$id]);
                    curl_pause($ch, \CURLPAUSE_CONT);
                }
            }

            ++$multi->execCounter;
            $active = 0;
            while (\CURLM_CALL_MULTI_PERFORM === ($err = curl_multi_exec($multi->handle, $active))) {
            }

            if (\CURLM_OK !== $err) {
                throw new TransportException(curl_multi_strerror($err));
            }

            while ($info = curl_multi_info_read($multi->handle)) {
                if (\CURLMSG_DONE !== $info['msg']) {
                    continue;
                }
                $result = $info['result'];
                $id = (int) $ch = $info['handle'];
                $waitFor = @curl_getinfo($ch, \CURLINFO_PRIVATE) ?: '_0';

                if (isset($responses[$id]) && self::retryNtlmOnFreshConnection($multi, $ch, $responses[$id]->ntlmOriginKey, $result)) {
                    continue;
                }

                if (\in_array($result, [\CURLE_SEND_ERROR, \CURLE_RECV_ERROR, /* CURLE_HTTP2 */ 16, /* CURLE_HTTP2_STREAM */ 92], true) && $waitFor[1] && 'C' !== $waitFor[0]) {
                    curl_multi_remove_handle($multi->handle, $ch);
                    $waitFor[1] = (string) ((int) $waitFor[1] - 1); // decrement the retry counter
                    curl_setopt($ch, \CURLOPT_PRIVATE, $waitFor);
                    curl_setopt($ch, \CURLOPT_FORBID_REUSE, true);

                    if (0 === curl_multi_add_handle($multi->handle, $ch)) {
                        continue;
                    }
                }

                if ((\CURLE_OK === $result && 'A' === $waitFor[0]) || (\CURLE_RECV_ERROR === $result && 'H' === $waitFor[0] && 400 <= ($responses[(int) $ch]->info['http_code'] ?? 0))) {
                    $multi->handlesActivity[$id][] = new FirstChunk();
                    curl_setopt($ch, \CURLOPT_PRIVATE, 'C'.$waitFor[1]);
                } elseif (\CURLE_OK === $result && 'H' === $waitFor[0] && (401 !== curl_getinfo($ch, \CURLINFO_RESPONSE_CODE) || !isset($multi->openHandles[$id][1]['auth_ntlm']))) {
                    // libcurl reports success when the connection closes before the end of the headers; a 401 ends in this state when curl gives up an NTLM handshake
                    $multi->handlesActivity[$id][] = null;
                    $multi->handlesActivity[$id][] = new TransportException(\sprintf('Connection closed before the end of the response headers for "%s".', UrlRedactor::redact(curl_getinfo($ch, \CURLINFO_EFFECTIVE_URL))));

                    continue;
                }

                $multi->handlesActivity[$id][] = null;
                $multi->handlesActivity[$id][] = \in_array($result, [\CURLE_OK, \CURLE_TOO_MANY_REDIRECTS], true)
                    || '_0' === $waitFor
                    || curl_getinfo($ch, \CURLINFO_SIZE_DOWNLOAD) === curl_getinfo($ch, \CURLINFO_CONTENT_LENGTH_DOWNLOAD)
                    || ('C' === $waitFor[0]
                        && 'OpenSSL SSL_read: SSL_ERROR_SYSCALL, errno 0' === curl_error($ch)
                        && -1.0 === curl_getinfo($ch, \CURLINFO_CONTENT_LENGTH_DOWNLOAD)
                        && \in_array('close', \array_map('strtolower', $responses[$id]->headers['connection'] ?? []), true)
                    )
                    ? null
                    : new TransportException(ucfirst(curl_error($ch) ?: curl_strerror($result)).\sprintf(' for "%s".', UrlRedactor::redact(curl_getinfo($ch, \CURLINFO_EFFECTIVE_URL))));
            }
        } finally {
            $multi->performing = false;
            self::removeHandles($multi);
        }
    }

    /**
     * @param CurlClientState $multi
     */
    private static function select(ClientState $multi, float $timeout): int
    {
        if ($multi->pauseExpiries) {
            $now = hrtime(true) / 1E9;

            foreach ($multi->pauseExpiries as $id => $pauseExpiry) {
                if ($now < $pauseExpiry) {
                    $timeout = min($timeout, $pauseExpiry - $now);
                    break;
                }

                unset($multi->pauseExpiries[$id]);
                curl_pause($multi->openHandles[$id][0], isset($multi->pausedHandles[$id]) ? \CURLPAUSE_RECV : \CURLPAUSE_CONT);
                curl_multi_add_handle($multi->handle, $multi->openHandles[$id][0]);
            }
        }

        // curl_multi_select() passes the timeout to curl as milliseconds in a signed
        // 32-bit int, so it rejects anything above 2147483.647 seconds: a warning on
        // PHP < 8.5, a ValueError since. A large timeout or max_duration reaches that.
        // The lower bound is clamped by the caller, in TransportResponseTrait.
        $timeout = min($timeout, 2147483.647);

        if (0 !== $selected = curl_multi_select($multi->handle, $timeout)) {
            return $selected;
        }

        if ($multi->pauseExpiries && 0 < $timeout -= hrtime(true) / 1E9 - $now) {
            usleep((int) (1E6 * $timeout));
        }

        return 0;
    }

    /**
     * Parses header lines as curl yields them to us.
     *
     * @param-immediately-invoked-callable $resolveRedirect
     */
    private static function parseHeaderLine($ch, string $data, array &$info, array &$headers, array &$trailers, ?array $options, CurlClientState $multi, int $id, ?string &$location, ?callable $resolveRedirect, ?LoggerInterface $logger): int
    {
        if (!str_ends_with($data, "\n")) {
            return 0;
        }

        $length = \strlen($data);

        // A single line feed is a valid line terminator too, see RFC 9112 section 2.2
        $data = rtrim($data, "\r\n")."\r\n";

        $waitFor = @curl_getinfo($ch, \CURLINFO_PRIVATE) ?: '_0';

        if ('A' === $waitFor[0] && str_starts_with($data, 'HTTP/')) {
            $waitFor[0] = 'H';
            curl_setopt($ch, \CURLOPT_PRIVATE, $waitFor);
        }

        if ('H' !== $waitFor[0]) {
            // Header lines received after the body are trailer fields
            if ('C' === $waitFor[0] && false !== $i = strpos($data, ':')) {
                $trailers[strtolower(trim(substr($data, 0, $i)))][] = trim(substr($data, $i + 1));
            }

            return $length;
        }

        $statusCode = curl_getinfo($ch, \CURLINFO_RESPONSE_CODE);

        if ($statusCode !== $info['http_code'] && !preg_match("#^HTTP/\d+(?:\.\d+)? {$statusCode}(?: |\r\n$)#", $data)) {
            return $length; // Ignore headers from responses to CONNECT requests
        }

        if ("\r\n" !== $data) {
            // Regular header line: add it to the list
            self::addResponseHeaders([substr($data, 0, -2)], $info, $headers);

            if (!str_starts_with($data, 'HTTP/')) {
                if (null === $location && 0 === stripos($data, 'Location:') && '' !== $value = trim(substr($data, 9, -2))) {
                    // curl ignores empty Location headers
                    $location = $value;
                }

                return $length;
            }

            if (\function_exists('openssl_x509_read') && $certinfo = curl_getinfo($ch, \CURLINFO_CERTINFO)) {
                $info['peer_certificate_chain'] = \array_map('openssl_x509_read', array_column($certinfo, 'Cert'));
            }

            if (300 <= $info['http_code'] && $info['http_code'] < 400 && null !== $options) {
                if (curl_getinfo($ch, \CURLINFO_REDIRECT_COUNT) === $options['max_redirects']) {
                    curl_setopt($ch, \CURLOPT_FOLLOWLOCATION, false);
                } elseif (303 === $info['http_code'] || ('POST' === $info['http_method'] && \in_array($info['http_code'], [301, 302], true))) {
                    curl_setopt($ch, \CURLOPT_POSTFIELDS, '');
                }
            }

            return $length;
        }

        // End of headers: handle informational responses, redirects, etc.

        if (200 > $statusCode) {
            $multi->handlesActivity[$id][] = new InformationalChunk($statusCode, $headers);
            $location = null;

            return $length;
        }

        $info['redirect_url'] = null;

        if (300 <= $statusCode && $statusCode < 400 && null !== $location && null !== $options) {
            $noContent = 303 === $statusCode || ('POST' === $info['http_method'] && \in_array($statusCode, [301, 302], true));

            try {
                $info['redirect_url'] = $resolveRedirect($ch, $location, $noContent);
            } catch (\Throwable $e) {
                // Exceptions must be reported through the response, they cannot escape a curl callback
                $multi->handlesActivity[$id][] = null;
                $multi->handlesActivity[$id][] = $e;

                return 0;
            }

            if (null === $info['redirect_url'] || (str_starts_with($info['redirect_url'], 'http:') && str_starts_with(curl_getinfo($ch, \CURLINFO_EFFECTIVE_URL), 'https:'))) {
                $options['max_redirects'] = curl_getinfo($ch, \CURLINFO_REDIRECT_COUNT);
                curl_setopt($ch, \CURLOPT_FOLLOWLOCATION, false);
                curl_setopt($ch, \CURLOPT_MAXREDIRS, $options['max_redirects']);
            } elseif ($noContent) {
                $info['http_method'] = 'HEAD' === $info['http_method'] ? 'HEAD' : 'GET';
                curl_setopt($ch, \CURLOPT_CUSTOMREQUEST, $info['http_method']);
            }
        }

        if (401 === $statusCode && isset($options['auth_ntlm']) && 0 === strncasecmp($headers['www-authenticate'][0] ?? '', 'NTLM ', 5)) {
            // Continue with NTLM auth
        } elseif (401 === $statusCode && isset($options['extra']['curl'][\CURLOPT_HTTPAUTH], $headers['www-authenticate'])) {
            // libcurl hides the body of an intermediate challenge. Only a body or the end of the transfer confirms a final 401.
            curl_setopt($ch, \CURLOPT_PRIVATE, 'A'.$waitFor[1]);
        } elseif ($statusCode < 300 || 400 <= $statusCode || null === $location || null === $options || curl_getinfo($ch, \CURLINFO_REDIRECT_COUNT) === $options['max_redirects']) {
            // Headers and redirects completed, time to get the response's content
            $multi->handlesActivity[$id][] = new FirstChunk();

            if ('HEAD' === $info['http_method'] || \in_array($statusCode, [204, 304], true)) {
                $waitFor = '_0'; // no content expected
                $info['trailers'] = [];
                $multi->handlesActivity[$id][] = null;
                $multi->handlesActivity[$id][] = null;
            } else {
                $waitFor[0] = 'C'; // C = content
            }

            curl_setopt($ch, \CURLOPT_PRIVATE, $waitFor);
        } elseif (null !== $info['redirect_url'] && $logger) {
            $logger->info(\sprintf('Redirecting: "%s %s"', $info['http_code'], UrlRedactor::redact($info['redirect_url'])));
        }

        $location = null;

        return $length;
    }

    /**
     * Handles servers that do not persist NTLM authentication across requests on a reused
     * TCP connection (e.g. IIS with authPersistNonNTLM=false). On such servers, libcurl
     * still considers the pooled socket authenticated client-side and skips the handshake,
     * but the server returns a fresh 401 + NTLM challenge that libcurl cannot pick up on
     * the same request, so the caller sees an unauthenticated 401.
     *
     * The discriminator is CURLINFO_NUM_CONNECTS == 0: no new connection was opened for
     * this request, so the socket came from the pool. A 401 + NTLM challenge on a brand
     * new socket is the legitimate first leg of libcurl's in-request 3-way handshake and
     * must NOT trigger this path.
     *
     * When detected, the deauthenticated socket is closed, the request is retried once on
     * a fresh one, and the origin is recorded so subsequent requests to it skip the pool
     * from the start.
     */
    private static function retryNtlmOnFreshConnection(CurlClientState $multi, \CurlHandle $ch, ?string $originKey, int $result): bool
    {
        if (null === $originKey
            || \CURLE_OK !== $result
            || 401 !== curl_getinfo($ch, \CURLINFO_RESPONSE_CODE)
            || 0 === (curl_getinfo($ch, \CURLINFO_HTTPAUTH_AVAIL) & \CURLAUTH_NTLM)
            || 0 !== curl_getinfo($ch, \CURLINFO_NUM_CONNECTS)
            || isset($multi->ntlmRequiresFreshConnection[$originKey])
        ) {
            return false;
        }

        $multi->ntlmRequiresFreshConnection[$originKey] = true;
        $multi->logger?->info(\sprintf('Discarding NTLM-deauthenticated connection to "%s" and retrying on a fresh one', $originKey));
        curl_setopt($ch, \CURLOPT_FORBID_REUSE, true);
        curl_multi_remove_handle($multi->handle, $ch);
        curl_setopt($ch, \CURLOPT_FRESH_CONNECT, true);

        return 0 === curl_multi_add_handle($multi->handle, $ch);
    }

    /**
     * Removes the handles of closed responses from the multi handle.
     *
     * Closing a response while performing defers this until performing ends.
     */
    private static function removeHandles(CurlClientState $multi): void
    {
        $handles = $multi->handlesToRemove;
        $multi->handlesToRemove = [];

        foreach ($handles as $id => $ch) {
            curl_multi_remove_handle($multi->handle, $ch);
            curl_setopt_array($ch, [
                \CURLOPT_NOPROGRESS => true,
                \CURLOPT_PROGRESSFUNCTION => null,
                \CURLOPT_HEADERFUNCTION => null,
                \CURLOPT_WRITEFUNCTION => null,
                \CURLOPT_READFUNCTION => null,
                \CURLOPT_INFILE => null,
            ]);
            unset($multi->handlesActivity[$id]);
        }

        if ($handles && !$multi->openHandles) {
            // Schedule DNS cache eviction for the next request
            $multi->dnsCache->evictions = $multi->dnsCache->evictions ?: $multi->dnsCache->removals;
            $multi->dnsCache->removals = $multi->dnsCache->hostnames = [];
        }
    }
}
