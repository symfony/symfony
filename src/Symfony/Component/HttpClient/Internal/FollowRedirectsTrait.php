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

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Contracts\HttpClient\ChunkInterface;

/**
 * Follows redirections in userland so that decorators can inspect each hop.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 */
trait FollowRedirectsTrait
{
    private array $noAuthOptions;

    /**
     * @param string                                                     $url                      An already prepared, absolute URL
     * @param string                                                     $host                     The host name found in $url
     * @param \Closure(string $host, string $url, array &$options): void $onRedirect               Called before each followed redirect
     * @param bool                                                       $useDecoratedMaxRedirects Whether the default "max_redirects" option of the decorated client sets the limit
     */
    private function followRedirects(string $method, string $url, string $host, array $options, \Closure $onRedirect, bool $useDecoratedMaxRedirects): AsyncResponse
    {
        if (0 >= $maxRedirects = $options['max_redirects']) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        // $url already contains the query: it must not be added again to redirect targets
        unset($options['query']);
        $options['max_redirects'] = 0;
        $redirectHeaders = [
            'scheme' => parse_url($url, \PHP_URL_SCHEME),
            'host' => $host,
            'port' => parse_url($url, \PHP_URL_PORT),
            'with_auth' => $options['headers'],
            'no_auth' => $options['headers'],
        ];
        $bodyOffset = \is_resource($options['body']) && stream_get_meta_data($options['body'])['seekable'] ? ftell($options['body']) : false;

        if (false !== $bodyOffset) {
            // Some transports can't rewind a stream, so the redirects of requests with a stream body are followed here
            unset($options['extra']['pre_connect_max_redirects']);
        }

        if (isset($options['normalized_headers']['host']) || isset($options['normalized_headers']['authorization']) || isset($options['normalized_headers']['cookie'])) {
            $redirectHeaders['no_auth'] = array_filter($redirectHeaders['no_auth'], static fn ($h) => 0 !== stripos($h, 'Host:') && 0 !== stripos($h, 'Authorization:') && 0 !== stripos($h, 'Cookie:'));
        }

        if (!isset($this->noAuthOptions)) {
            $this->noAuthOptions = ['auth_basic' => null, 'auth_bearer' => null];

            try {
                $this->client->withOptions(['auth_ntlm' => null]);
                $this->noAuthOptions['auth_ntlm'] = null;
            } catch (\InvalidArgumentException) {
                // The decorated client doesn't support NTLM
            }
        }

        $noAuthOptions = $this->noAuthOptions;
        $defaultMaxRedirects = null;

        if ($useDecoratedMaxRedirects) {
            // The decorated client tells which limit it sets by default, since it gets "max_redirects: 0"
            $options['extra']['on_default_max_redirects'] = static function (int $maxRedirects) use (&$defaultMaxRedirects): void {
                $defaultMaxRedirects ??= $maxRedirects;
            };
        }

        $followCrossOrigin = $options['follow_cross_origin_redirects'] ?? null;

        if (null === $followCrossOrigin) {
            // The decorated client tells when it doesn't follow such redirects by default, so that they aren't followed here either
            $options['extra']['on_default_follow_cross_origin_redirects'] = static function (bool $follow) use (&$followCrossOrigin): void {
                $followCrossOrigin = $follow;
            };
        }

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use (&$method, &$options, $maxRedirects, &$defaultMaxRedirects, &$followCrossOrigin, &$redirectHeaders, $noAuthOptions, $onRedirect, $bodyOffset): \Generator {
            if (null !== $chunk->getError() || $chunk->isTimeout() || !$chunk->isFirst()) {
                yield $chunk;

                return;
            }

            $statusCode = $context->getStatusCode();
            $maxRedirects = $defaultMaxRedirects ?? $maxRedirects;

            // Redirects followed by the decorated client are returned as is
            if ($statusCode < 300 || 400 <= $statusCode || 0 >= $maxRedirects || 0 < $context->getResponse()->getInfo('redirect_count') || null === ($url = $context->getInfo('redirect_url')) || (str_starts_with($url, 'http:') && str_starts_with($context->getInfo('url'), 'https:'))) {
                $context->passthru();

                yield $chunk;

                return;
            }

            // Redirect targets are not URI templates
            $url = strtr($url, ['{' => '%7B', '}' => '%7D']);
            $host = parse_url($url, \PHP_URL_HOST);
            $port = parse_url($url, \PHP_URL_PORT);
            $sameOrigin = parse_url($url, \PHP_URL_SCHEME) === $redirectHeaders['scheme'] && $redirectHeaders['host'] === $host && ($redirectHeaders['port'] ?? null) === $port;

            if (!$sameOrigin && !($followCrossOrigin ?? true)) {
                $context->passthru();

                yield $chunk;

                return;
            }

            $onRedirect($host, $url, $options);

            // Do like curl and browsers: turn POST to GET on 301, 302 and 303
            if (303 === $statusCode || 'POST' === $method && \in_array($statusCode, [301, 302], true)) {
                $method = 'HEAD' === $method ? 'HEAD' : 'GET';
                unset($options['body'], $options['json']);

                if (isset($options['normalized_headers']['content-length']) || isset($options['normalized_headers']['content-type']) || isset($options['normalized_headers']['transfer-encoding'])) {
                    $filterContentHeaders = static fn ($h) => 0 !== stripos($h, 'Content-Length:') && 0 !== stripos($h, 'Content-Type:') && 0 !== stripos($h, 'Transfer-Encoding:');
                    $options['headers'] = array_filter($options['headers'], $filterContentHeaders);
                    $redirectHeaders['no_auth'] = array_filter($redirectHeaders['no_auth'], $filterContentHeaders);
                    $redirectHeaders['with_auth'] = array_filter($redirectHeaders['with_auth'], $filterContentHeaders);
                }
            } elseif (false !== $bodyOffset && isset($options['body'])) {
                fseek($options['body'], $bodyOffset);
            } elseif (!\is_string($options['body'] ?? '')) {
                throw new TransportException(\sprintf('Cannot follow the redirect to "%s": the request body cannot be read again.', UrlRedactor::redact($url)));
            }

            // Authorization and Cookie headers MUST NOT follow except for the initial scheme, host and port
            $options['headers'] = $sameOrigin ? $redirectHeaders['with_auth'] : $redirectHeaders['no_auth'];

            // Once a redirect is followed here, the next ones are followed here too
            $options['extra']['pre_connect_max_redirects'] = 0;
            unset($options['extra']['on_default_max_redirects'], $options['extra']['on_default_follow_cross_origin_redirects']);

            static $redirectCount = 0;
            $context->setInfo('redirect_count', ++$redirectCount);

            // The decorated client must not add its default credentials either
            $context->replaceRequest($method, $url, $sameOrigin ? $options : [
                'headers' => $options['headers'] + ['Authorization' => [], 'Cookie' => []],
                'extra' => ['skip_default_credentials' => true] + ($options['extra'] ?? []),
            ] + $noAuthOptions + $options);

            if ($redirectCount >= $maxRedirects) {
                $context->passthru();
            }
        });
    }
}
