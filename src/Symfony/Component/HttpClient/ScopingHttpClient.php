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

use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Service\ShutdownInterface;

/**
 * Auto-configure the default options based on the requested URL.
 *
 * @author Anthony Martin <anthony.martin@sensiolabs.com>
 */
class ScopingHttpClient implements HttpClientInterface, ResetInterface
{
    use HttpClientTrait;

    private array $configuredOptions = [];
    private array $baseUris = [];

    /**
     * @param array $defaultOptionsByRegexp The default options, indexed by the regexp that the URL of a request must match.
     *                                      A regexp should end with a "/", for example "https://api\.github\.com/",
     *                                      so that it doesn't match other hosts.
     */
    public function __construct(
        private HttpClientInterface $client,
        private array $defaultOptionsByRegexp,
        private ?string $defaultRegexp = null,
    ) {
        if (null !== $defaultRegexp && !isset($defaultOptionsByRegexp[$defaultRegexp])) {
            throw new InvalidArgumentException(\sprintf('No options are mapped to the provided "%s" default regexp.', $defaultRegexp));
        }
    }

    public static function forBaseUri(HttpClientInterface $client, string $baseUri, array $defaultOptions = [], ?string $regexp = null): self
    {
        $regexp ??= preg_quote(self::removeUserinfo(implode('', self::resolveUrl(self::parseUrl('.'), self::parseUrl($baseUri)))));

        $defaultOptions['base_uri'] = $baseUri;

        return new self($client, [$regexp => $defaultOptions], $regexp);
    }

    /**
     * Builds a client scoped to several base URIs, the first one being the default.
     *
     * The scope matches all of them, so the options keep applying whichever one a request
     * is resolved against, for instance when RetryableHttpClient rotates them.
     *
     * @param non-empty-list<string> $baseUris
     */
    public static function forBaseUris(HttpClientInterface $client, array $baseUris, array $defaultOptions = [], ?string $regexp = null): self
    {
        if (!$baseUris) {
            throw new InvalidArgumentException('At least one base URI must be provided.');
        }

        $regexp ??= implode('|', array_map(
            static fn (string $baseUri) => preg_quote(self::removeUserinfo(implode('', self::resolveUrl(self::parseUrl('.'), self::parseUrl($baseUri))))),
            $baseUris,
        ));

        $defaultOptions['base_uri'] = $baseUris[0];

        $client = new self($client, [$regexp => $defaultOptions], $regexp);
        $client->baseUris = $baseUris;

        return $client;
    }

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $defaultCredentials = [];

        if ($this->configuredOptions) {
            // The options given to withOptions() are defaults too, but they take precedence over the ones of the scopes
            $options = self::mergeDefaultOptions($options, $this->configuredOptions, true, $defaultCredentials);

            // Headers given as empty must keep removing the ones of the scopes
            $options['headers'] += array_filter($options['normalized_headers'], static fn ($h) => !$h);
        }

        $scopeBaseUri = null;
        if (\in_array($options['base_uri'] ?? null, $this->baseUris, true)) {
            // like the default base URI, the other ones of the scope come with its query and its options
            $scopeBaseUri = $options['base_uri'];
            unset($options['base_uri']);
        }

        $url = self::parseUrl($url, $options['query'] ?? []);
        $resolved = false;

        if (\is_string($options['base_uri'] ?? null)) {
            $options['base_uri'] = self::parseUrl($options['base_uri']);
            $resolved = true;
        }

        $useDefaultScope = null !== $this->defaultRegexp && null === $url['scheme'] && !isset($options['base_uri']);
        if (!$useDefaultScope) {
            try {
                $url = implode('', self::resolveUrl($url, $options['base_uri'] ?? null, $this->configuredOptions['query'] ?? []));
            } catch (InvalidArgumentException $e) {
                if (null === $this->defaultRegexp) {
                    throw $e;
                }

                $useDefaultScope = true;
            }
        }

        if ($useDefaultScope) {
            $requestOptions = $options;
            $defaultOptions = $this->defaultOptionsByRegexp[$this->defaultRegexp];
            if (null !== $scopeBaseUri) {
                $defaultOptions['base_uri'] = $scopeBaseUri;
            }
            $options = self::mergeDefaultOptions($options, $defaultOptions, true);
            if (\is_string($options['base_uri'] ?? null)) {
                $options['base_uri'] = self::parseUrl($options['base_uri']);
                $resolved = true;
            }
            $url = implode('', self::resolveUrl($url, $options['base_uri'] ?? null, self::mergeDefaultQuery($this->configuredOptions['query'] ?? [], $defaultOptions['query'] ?? [])));

            // A network-path reference can point outside of the base URI's authority: the options of the default scope must not follow it
            $resolvedUrl = self::parseUrl($url);
            if ($resolvedUrl['scheme'].$resolvedUrl['authority'] !== $options['base_uri']['scheme'].$options['base_uri']['authority']) {
                $options = $requestOptions;
                $useDefaultScope = false;
            }
        }

        if ($resolved) {
            unset($options['base_uri']);
        }

        foreach ($this->defaultOptionsByRegexp as $regexp => $defaultOptions) {
            if (preg_match("{{$regexp}}A", self::removeUserinfo($url))) {
                if (!$useDefaultScope || $regexp !== $this->defaultRegexp) {
                    $options = self::mergeDefaultOptions($options, $defaultOptions, true);
                }
                break;
            }
        }

        if ($options['normalized_headers']['authorization'] ?? false) {
            unset($defaultCredentials['auth_basic'], $defaultCredentials['auth_bearer']);
        }

        if ($defaultCredentials) {
            self::checkDefaultCredentials($defaultCredentials, self::parseUrl($url), $this->configuredOptions['base_uri'] ?? (null !== $this->defaultRegexp ? $this->defaultOptionsByRegexp[$this->defaultRegexp]['base_uri'] ?? null : null));
        }

        // Transports must not follow the redirects of NoPrivateNetworkHttpClient, since each redirect target can have its own scope
        unset($options['extra']['pre_connect_max_redirects']);

        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    /**
     * @param bool $shutdown Whether the client is being shut down
     */
    public function reset(/* bool $shutdown = false */): void
    {
        if ($this->client instanceof ShutdownInterface) {
            $this->client->reset(...\func_get_args());
        } elseif ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }

    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);

        // A base URI that is not a string replaces the previous one, but only the decorated client can use it, e.g. RetryableHttpClient
        if (\array_key_exists('base_uri', $options) && !\is_string($options['base_uri'])) {
            unset($options['base_uri'], $clone->configuredOptions['base_uri']);
        }

        if (!$options) {
            return $clone;
        }

        // The options of the scopes are passed as options of the requests, so they would take precedence over these ones in the decorated client
        $options = self::mergeDefaultOptions($options, $clone->configuredOptions, true);
        $options['headers'] += array_filter($options['normalized_headers'], static fn ($h) => !$h);
        $options['query'] = self::mergeDefaultQuery($options['query'], $clone->configuredOptions['query'] ?? []);

        unset($options['normalized_headers']);
        $clone->configuredOptions = $options;

        return $clone;
    }

    private static function removeUserinfo(string $url): string
    {
        return preg_replace('{^([^:/?#]++://)[^/?#]*@}', '$1', $url);
    }
}
