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

use Symfony\Component\HttpClient\Internal\FollowRedirectsTrait;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Service\ShutdownInterface;

/**
 * Decorator that resolves host names using a custom resolver before delegating to the transport.
 *
 * The resolver is called for the requested host and for the host of every followed redirect. When it
 * returns an IP address, the result is injected into the "resolve" option so that the transport connects
 * to that IP without performing its own DNS resolution. When it returns null, the transport's default
 * DNS resolution is used. Hosts that are already in the "resolve" option or that are IP addresses are
 * not passed to it.
 *
 * Note that using this decorator opts out of the asynchronous and cached DNS resolution that the curl
 * and amphp transports provide; the resolver is responsible for any caching it needs.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
final class DnsResolvingHttpClient implements HttpClientInterface, ShutdownInterface
{
    use AsyncDecoratorTrait;
    use FollowRedirectsTrait;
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

        $host = parse_url($url['authority'], \PHP_URL_HOST);
        $url = implode('', $url);

        $resolver = $this->resolver;
        $resolve = static function (string $host, string $url, array &$options) use ($resolver): void {
            if (isset($options['resolve'][$host]) || false !== filter_var(trim($host, '[]'), \FILTER_VALIDATE_IP)) {
                return;
            }

            if (null !== $ip = $resolver($host)) {
                $options['resolve'][$host] = $ip;
            }
        };

        unset($options['extra']['pre_connect_max_redirects']);

        $resolve($host, $url, $options);

        return $this->followRedirects($method, $url, $host, $options, $resolve, !isset($givenOptions['max_redirects']) && !isset($this->configuredOptions['max_redirects']));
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

    public function reset(bool $shutdown = false): void
    {
        if ($this->resolver instanceof ShutdownInterface) {
            $this->resolver->reset($shutdown);
        } elseif ($this->resolver instanceof ResetInterface) {
            $this->resolver->reset();
        }

        if ($this->client instanceof ShutdownInterface) {
            $this->client->reset($shutdown);
        } elseif ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }
}
