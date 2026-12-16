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
 * so it must block private destinations on its own. The IP of the proxy and
 * the host of the request are checked, but not the hosts of redirects.
 *
 * @author Hallison Boaventura <hallisonboaventura@gmail.com>
 * @author Nicolas Grekas <p@tchwork.com>
 */
final class NoPrivateNetworkHttpClient implements HttpClientInterface, ResetInterface
{
    use AsyncDecoratorTrait;
    use HttpClientTrait;

    private array $defaultOptions = self::OPTIONS_DEFAULTS;
    private array $configuredOptions = [];
    private HttpClientInterface $client;
    private ?array $subnets;
    private array $allowList;
    private int $ipFlags;
    private \ArrayObject $dnsCache;

    /**
     * @param string|array|null $subnets   String or array of subnets using CIDR notation that should be considered private.
     *                                     If null is passed, the standard private subnets will be used.
     * @param string|array      $allowList String or array of IPs/subnets using CIDR notation that should be allowed
     *                                     even when they would otherwise match the private subnets. Useful e.g. to allow
     *                                     reaching a local proxy or a known internal host while still blocking the rest
     *                                     of the private network.
     */
    public function __construct(HttpClientInterface $client, string|array|null $subnets = null, string|array $allowList = [])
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
        $this->allowList = (array) $allowList;

        if (\FILTER_FLAG_IPV6 === $ipFlags) {
            // Block IPv4-mapped addresses too, since they reach IPv4 hosts
            $this->subnets[] = '::ffff:0:0/96';
        }

        $this->ipFlags = $ipFlags;
        $this->dnsCache = new \ArrayObject();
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
                $defaultMaxRedirects ??= $maxRedirects;
            };
        }

        $host = parse_url($url['authority'], \PHP_URL_HOST);
        $url = implode('', $url);

        $ip = self::dnsResolve($this->dnsCache, $host, $this->ipFlags, $options);
        self::ipCheck($ip, $this->subnets, $this->allowList, $this->ipFlags, $host, $url);

        $onProgress = $options['on_progress'] ?? null;
        $preConnect = $options['extra']['pre_connect'] ?? null;
        $subnets = $this->subnets;
        $allowList = $this->allowList;
        $ipFlags = $this->ipFlags;

        $options['on_progress'] = static function (int $dlNow, int $dlSize, array $info) use ($onProgress, $subnets, $allowList, $ipFlags): void {
            static $lastPrimaryIp = '';

            if (!\in_array($info['primary_ip'] ?? '', ['', $lastPrimaryIp], true)) {
                self::ipCheck($info['primary_ip'], $subnets, $allowList, $ipFlags, null, $info['url']);
                $lastPrimaryIp = $info['primary_ip'];
            }

            null !== $onProgress && $onProgress($dlNow, $dlSize, $info);
        };

        // Transports that support the "pre_connect" option call it before connecting to the IP of a host or of a proxy
        $preConnectCalled = false;
        $options['extra']['pre_connect'] = static function (string $ip, string $host, int $port, string $url) use ($preConnect, $subnets, $allowList, $ipFlags, &$preConnectCalled): void {
            $preConnectCalled = true;
            self::ipCheck($ip, $subnets, $allowList, $ipFlags, $host, $url);

            null !== $preConnect && $preConnect($ip, $host, $port, $url);
        };

        if (0 >= $maxRedirects = $options['max_redirects']) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        // Clients that don't support "pre_connect" don't check each connection, so they must not follow redirects
        $options['max_redirects'] = 0;
        $options['extra']['pre_connect_max_redirects'] = $maxRedirects;

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use ($maxRedirects, &$defaultMaxRedirects, &$preConnectCalled): \Generator {
            if (null !== $chunk->getError() || $chunk->isTimeout() || !$chunk->isFirst()) {
                yield $chunk;

                return;
            }

            $statusCode = $context->getStatusCode();

            // Only clients that support "pre_connect" follow redirects, and AmpHttpClient does not call "pre_connect" for pooled connections
            if (0 < ($defaultMaxRedirects ?? $maxRedirects) && !$preConnectCalled && !$context->getInfo('redirect_count') && 300 <= $statusCode && $statusCode < 400 && null !== $redirectUrl = $context->getInfo('redirect_url')) {
                throw new TransportException(\sprintf('The client decorated by "%s" must support the "pre_connect" option to follow the redirect to "%s".', self::class, $redirectUrl));
            }

            $context->passthru();

            yield $chunk;
        });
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

    private static function ipCheck(string $ip, ?array $subnets, array $allowList, int $ipFlags, ?string $host, string $url): void
    {
        if (null === $subnets) {
            // Quick check, but not reliable enough, see https://github.com/php/php-src/issues/16944
            $ipFlags |= \FILTER_FLAG_NO_PRIV_RANGE | \FILTER_FLAG_NO_RES_RANGE;
        }

        if (false !== filter_var($ip, \FILTER_VALIDATE_IP, $ipFlags) && !IpUtils::checkIp($ip, $subnets ?? IpUtils::PRIVATE_SUBNETS)) {
            return;
        }

        if ($allowList && false !== filter_var($ip, \FILTER_VALIDATE_IP) && IpUtils::checkIp($ip, $allowList)) {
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
