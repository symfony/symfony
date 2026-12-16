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
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Decorator that resolves host names using a custom resolver before delegating to the transport.
 *
 * The resolver is called for the requested host and for the host of every followed redirect. When it
 * returns an IP address, the transport connects to that IP without performing its own DNS resolution.
 * When it returns null, the transport's default DNS resolution is used. Hosts that are already in the
 * "resolve" option or that are IP addresses are not passed to it. When a proxy is used, the proxy
 * resolves host names on its own.
 *
 * Note that using this decorator opts out of the asynchronous and cached DNS resolution that the curl
 * and amphp transports provide; the resolver is responsible for any caching it needs.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
final class DnsResolvingHttpClient implements HttpClientInterface, ResetInterface
{
    use AsyncDecoratorTrait;
    use HttpClientTrait;

    private array $defaultOptions = self::OPTIONS_DEFAULTS;
    private array $configuredOptions = [];

    /** @var callable(string): ?string */
    private $resolver;

    /**
     * @param callable(string $host): ?string $resolver Returns the IP address the given host name should resolve to,
     *                                                  or null to let the transport perform its default DNS resolution
     */
    public function __construct(
        private HttpClientInterface $client,
        callable $resolver,
    ) {
        $this->resolver = $resolver;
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
        $resolver = $this->resolver;

        if (!isset($options['resolve'][$host]) && false === filter_var(trim($host, '[]'), \FILTER_VALIDATE_IP) && null !== $ip = $resolver($host)) {
            $options['resolve'][$host] = $ip;
        }

        // Transports that support "pre_connect_resolver" use the resolver for the hosts of redirects too
        $outerResolver = $options['extra']['pre_connect_resolver'] ?? null;
        $options['extra']['pre_connect_resolver'] = null === $outerResolver ? $resolver : static fn (string $host): ?string => $outerResolver($host) ?? $resolver($host);

        // These transports also call "pre_connect" before each connection, including to IP addresses
        $preConnect = $options['extra']['pre_connect'] ?? null;
        $preConnectCalled = false;
        $options['extra']['pre_connect'] = static function (string $ip, string $host, int $port, string $url) use ($preConnect, &$preConnectCalled): void {
            $preConnectCalled = true;

            null !== $preConnect && $preConnect($ip, $host, $port, $url);
        };

        if (0 >= $maxRedirects = $options['max_redirects']) {
            return new AsyncResponse($this->client, $method, $url, $options);
        }

        // Clients that don't support "pre_connect_resolver" would resolve the hosts of redirects without the resolver, so they must not follow redirects
        $options['max_redirects'] = 0;
        $options['extra']['pre_connect_max_redirects'] = $maxRedirects;

        return new AsyncResponse($this->client, $method, $url, $options, static function (ChunkInterface $chunk, AsyncContext $context) use ($maxRedirects, &$defaultMaxRedirects, &$preConnectCalled): \Generator {
            if (null !== $chunk->getError() || $chunk->isTimeout() || !$chunk->isFirst()) {
                yield $chunk;

                return;
            }

            $statusCode = $context->getStatusCode();

            // Only clients that support "pre_connect_resolver" follow redirects, and AmpHttpClient does not call "pre_connect" for pooled connections
            if (0 < ($defaultMaxRedirects ?? $maxRedirects) && !$preConnectCalled && !$context->getInfo('redirect_count') && 300 <= $statusCode && $statusCode < 400 && null !== $redirectUrl = $context->getInfo('redirect_url')) {
                throw new TransportException(\sprintf('The client decorated by "%s" must support the "pre_connect_resolver" option to follow the redirect to "%s".', self::class, $redirectUrl));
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
        if ($this->resolver instanceof ResetInterface) {
            $this->resolver->reset();
        }

        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }
}
