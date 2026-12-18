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

use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\AsyncContext;
use Symfony\Component\HttpClient\Response\AsyncResponse;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Decorator that blocks requests to private networks by default.
 *
 * Behind an HTTP proxy, the proxy resolves the hosts of the requests itself,
 * so it must block private destinations on its own.
 *
 * @author Hallison Boaventura <hallisonboaventura@gmail.com>
 * @author Nicolas Grekas <p@tchwork.com>
 */
final class NoPrivateNetworkHttpClient implements HttpClientInterface, LoggerAwareInterface, ResetInterface
{
    use AsyncDecoratorTrait;
    use HttpClientTrait;

    private array $defaultOptions = self::OPTIONS_DEFAULTS;
    private array $configuredOptions = [];
    private HttpClientInterface $client;
    private ?array $subnets;
    private int $ipFlags;
    private \ArrayObject $dnsCache;
    private array $noAuthOptions = ['auth_basic' => null, 'auth_bearer' => null];

    /**
     * @param string|array|null $subnets String or array of subnets using CIDR notation that should be considered private.
     *                                   If null is passed, the standard private subnets will be used.
     */
    public function __construct(HttpClientInterface $client, string|array|null $subnets = null)
    {
        if (!class_exists(IpUtils::class)) {
            throw new \LogicException(\sprintf('You cannot use "%s" if the HttpFoundation component is not installed. Try running "composer require symfony/http-foundation".', __CLASS__));
        }

        if (null === $subnets) {
            $ipFlags = \FILTER_FLAG_IPV4 | \FILTER_FLAG_IPV6;
        } else {
            $ipFlags = 0;
            foreach ((array) $subnets as $subnet) {
                $ipFlags |= str_contains($subnet, ':') ? \FILTER_FLAG_IPV6 : \FILTER_FLAG_IPV4;
            }
        }

        if (!\defined('STREAM_PF_INET6')) {
            $ipFlags &= ~\FILTER_FLAG_IPV6;
        }

        $this->client = $client;
        $this->subnets = null !== $subnets ? (array) $subnets : null;

        if (\FILTER_FLAG_IPV6 === $ipFlags) {
            // Block IPv4-mapped addresses too, since they reach IPv4 hosts
            $this->subnets[] = '::ffff:0:0/96';
        }

        $this->ipFlags = $ipFlags;
        $this->dnsCache = new \ArrayObject();

        try {
            $client->withOptions(['auth_ntlm' => null]);
            $this->noAuthOptions['auth_ntlm'] = null;
        } catch (\InvalidArgumentException $e) {
            // The decorated client doesn't support NTLM
        }
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $givenOptions = $options;
        [$url, $options] = self::prepareRequest($method, $url, $options, $this->defaultOptions, true);

        // Pass only the options given to this decorator and the ones it needs, so that the decorated client applies its default options to the others
        $options = array_intersect_key($options, $givenOptions + $this->configuredOptions + ['headers' => true, 'normalized_headers' => true, 'body' => true, 'resolve' => true, 'max_redirects' => true]);

        // Credentials removed by the request must not be added back by the decorated client
        foreach (['auth_basic', 'auth_bearer'] as $name) {
            if (\array_key_exists($name, $givenOptions) && !$givenOptions[$name]) {
                $options[$name] = null;
            }
        }

        if (!isset(self::normalizeHeaders($givenOptions['headers'] ?? [])['accept'])) {
            unset($options['normalized_headers']['accept']);
            $options['headers'] = array_merge([], ...array_values($options['normalized_headers']));
        }

        $defaultMaxRedirects = null;

        if (!isset($givenOptions['max_redirects']) && !isset($this->configuredOptions['max_redirects'])) {
            // The decorated client tells which limit it sets by default, since it gets "max_redirects: 0"
            $options['extra']['on_default_max_redirects'] = static function (int $maxRedirects) use (&$defaultMaxRedirects): void {
                $defaultMaxRedirects = $defaultMaxRedirects ?? $maxRedirects;
            };
        }

        $redirectHeaders = parse_url($url['authority']);
        $redirectHeaders['scheme'] = $url['scheme'];
        $host = $redirectHeaders['host'];
        $url = implode('', $url);
        $dnsCache = $this->dnsCache;

        $ip = self::dnsResolve($dnsCache, $host, $this->ipFlags, $options);
        self::ipCheck($ip, $this->subnets, $this->ipFlags, $host, $url);

        $onProgress = $options['on_progress'] ?? null;
        $preConnect = $options['extra']['pre_connect'] ?? null;
        $subnets = $this->subnets;
        $ipFlags = $this->ipFlags;

        $options['on_progress'] = static function (int $dlNow, int $dlSize, array $info) use ($onProgress, $subnets, $ipFlags): void {
            static $lastPrimaryIp = '';

            if (!\in_array($info['primary_ip'] ?? '', ['', $lastPrimaryIp], true)) {
                self::ipCheck($info['primary_ip'], $subnets, $ipFlags, null, $info['url']);
                $lastPrimaryIp = $info['primary_ip'];
            }

            null !== $onProgress && $onProgress($dlNow, $dlSize, $info);
        };

        // Transports that support the "pre_connect" option call it before connecting to the IP of a host or of a proxy
        $options['extra']['pre_connect'] = static function (string $ip, string $host, int $port, string $url) use ($preConnect, $subnets, $ipFlags): void {
            self::ipCheck($ip, $subnets, $ipFlags, $host, $url);

            null !== $preConnect && $preConnect($ip, $host, $port, $url);
        };

        if (0 >= $maxRedirects = $options['max_redirects']) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        // Transports that support "pre_connect" follow redirects when they can check each connection, other clients return them to be followed here
        $options['max_redirects'] = 0;

        if (\FILTER_FLAG_IPV6 !== $ipFlags) {
            // Transports resolve hosts to IPv4 first, so redirects are followed here when only IPv6 subnets are given
            $options['extra']['pre_connect_max_redirects'] = $maxRedirects;
        }

        // $url already contains the query: it must not be added again to redirect targets
        unset($options['query']);
        $redirectHeaders['with_auth'] = $redirectHeaders['no_auth'] = $options['headers'];
        $bodyOffset = \is_resource($options['body']) && stream_get_meta_data($options['body'])['seekable'] ? ftell($options['body']) : false;

        if (false !== $bodyOffset) {
            // Some transports can't rewind a stream, so the redirects of requests with a stream body are followed here
            unset($options['extra']['pre_connect_max_redirects']);
        }

        if (isset($options['normalized_headers']['host']) || isset($options['normalized_headers']['authorization']) || isset($options['normalized_headers']['cookie'])) {
            $redirectHeaders['no_auth'] = array_filter($redirectHeaders['no_auth'], static fn ($h) => 0 !== stripos($h, 'Host:') && 0 !== stripos($h, 'Authorization:') && 0 !== stripos($h, 'Cookie:'));
        }

        $noAuthOptions = $this->noAuthOptions;

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use (&$method, &$options, $maxRedirects, &$defaultMaxRedirects, &$redirectHeaders, $noAuthOptions, $subnets, $ipFlags, $dnsCache, $bodyOffset): \Generator {
            if (null !== $chunk->getError() || $chunk->isTimeout() || !$chunk->isFirst()) {
                yield $chunk;

                return;
            }

            $statusCode = $context->getStatusCode();

            $maxRedirects = $defaultMaxRedirects ?? $maxRedirects;

            // Redirects followed by the decorated client are returned as is
            if ($statusCode < 300 || 400 <= $statusCode || 0 >= $maxRedirects || 0 < $context->getResponse()->getInfo('redirect_count') || null === $url = $context->getInfo('redirect_url')) {
                $context->passthru();

                yield $chunk;

                return;
            }

            // Redirect targets are not URI templates
            $url = strtr($url, ['{' => '%7B', '}' => '%7D']);
            $host = parse_url($url, \PHP_URL_HOST);
            $ip = self::dnsResolve($dnsCache, $host, $ipFlags, $options);
            self::ipCheck($ip, $subnets, $ipFlags, $host, $url);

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
                throw new TransportException(\sprintf('Cannot follow the redirect to "%s": the request body cannot be read again.', $url));
            }

            // Authorization and Cookie headers MUST NOT follow except for the initial scheme, host and port
            $port = parse_url($url, \PHP_URL_PORT);
            $sameOrigin = parse_url($url, \PHP_URL_SCHEME).':' === $redirectHeaders['scheme'] && $redirectHeaders['host'] === $host && ($redirectHeaders['port'] ?? null) === $port;
            $options['headers'] = $sameOrigin ? $redirectHeaders['with_auth'] : $redirectHeaders['no_auth'];

            // Once a redirect is followed here, the next ones are followed here too
            $options['extra']['pre_connect_max_redirects'] = 0;
            unset($options['extra']['on_default_max_redirects']);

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

    /**
     * @deprecated since Symfony 7.1, configure the logger on the wrapped HTTP client directly instead
     */
    public function setLogger(LoggerInterface $logger): void
    {
        trigger_deprecation('symfony/http-client', '7.1', 'Configure the logger on the wrapped HTTP client directly instead.');

        if ($this->client instanceof LoggerAwareInterface) {
            $this->client->setLogger($logger);
        }
    }

    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);
        $clone->defaultOptions = self::mergeDefaultOptions($options, $this->defaultOptions);
        $clone->defaultOptions['query'] = self::mergeDefaultQuery($clone->defaultOptions['query'], $this->defaultOptions['query'] ?? []);
        $clone->configuredOptions = $options + $this->configuredOptions;

        return $clone;
    }

    public function reset(): void
    {
        $this->dnsCache->exchangeArray([]);

        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }

    private static function dnsResolve(\ArrayObject $dnsCache, string $host, int $ipFlags, array &$options): string
    {
        // The zone identifier of an IPv6 literal isn't part of the address that transports connect to
        $ip = '[' === ($host[0] ?? '') ? strstr(substr($host, 1, -1).'%', '%', true) : $host;

        if ($ip = filter_var($ip, \FILTER_VALIDATE_IP) ?: $options['resolve'][$host] ?? false) {
            return $ip;
        }

        if ($dnsCache->offsetExists($host)) {
            return $options['resolve'][$host] = $dnsCache[$host];
        }

        if ((\FILTER_FLAG_IPV4 & $ipFlags) && $ip = gethostbynamel($host)) {
            return $options['resolve'][$host] = $dnsCache[$host] = $ip[0];
        }

        if (!(\FILTER_FLAG_IPV6 & $ipFlags)) {
            return $host;
        }

        if ($ip = @dns_get_record($host, \DNS_AAAA)) {
            $ip = $ip[0]['ipv6'];
        } elseif (\extension_loaded('sockets')) {
            if (!$info = socket_addrinfo_lookup($host, 0, ['ai_socktype' => \SOCK_STREAM, 'ai_family' => \AF_INET6])) {
                return $host;
            }

            $ip = socket_addrinfo_explain($info[0])['ai_addr']['sin6_addr'];
        } elseif ('localhost' === $host || 'localhost.' === $host) {
            $ip = '::1';
        } else {
            return $host;
        }

        return $options['resolve'][$host] = $dnsCache[$host] = $ip;
    }

    private static function ipCheck(string $ip, ?array $subnets, int $ipFlags, ?string $host, string $url): void
    {
        if (null === $subnets) {
            // Quick check, but not reliable enough, see https://github.com/php/php-src/issues/16944
            $ipFlags |= \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE;
        }

        if (false !== filter_var($ip, \FILTER_VALIDATE_IP, $ipFlags) && !IpUtils::checkIp($ip, $subnets ?? IpUtils::PRIVATE_SUBNETS)) {
            return;
        }

        if (null !== $host) {
            $type = 'Host';
        } else {
            $host = $ip;
            $type = 'IP';
        }

        throw new TransportException($type.\sprintf(' "%s" is blocked for "%s".', $host, $url));
    }
}
