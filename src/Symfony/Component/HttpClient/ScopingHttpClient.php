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
use Symfony\Component\HttpClient\Exception\InvalidArgumentException;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Auto-configure the default options based on the requested URL.
 *
 * @author Anthony Martin <anthony.martin@sensiolabs.com>
 */
class ScopingHttpClient implements HttpClientInterface, ResetInterface, LoggerAwareInterface
{
    use HttpClientTrait;

    private array $configuredOptions = [];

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

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ($this->configuredOptions) {
            // The options given to withOptions() are defaults too, but they take precedence over the ones of the scopes
            $options = self::mergeDefaultOptions($options, $this->configuredOptions, true);

            // Headers given as empty must keep removing the ones of the scopes
            $options['headers'] += array_filter($options['normalized_headers'], static fn ($h) => !$h);
        }

        $e = null;
        $url = self::parseUrl($url, $options['query'] ?? []);
        $resolved = false;

        if (\is_string($options['base_uri'] ?? null)) {
            $options['base_uri'] = self::parseUrl($options['base_uri']);
            $resolved = true;
        }

        try {
            $url = implode('', self::resolveUrl($url, $options['base_uri'] ?? null, $this->configuredOptions['query'] ?? []));
        } catch (InvalidArgumentException $e) {
            if (null === $this->defaultRegexp) {
                throw $e;
            }

            $requestOptions = $options;
            $defaultOptions = $this->defaultOptionsByRegexp[$this->defaultRegexp];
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
                $e = null;
            }
        }

        if ($resolved) {
            unset($options['base_uri']);
        }

        foreach ($this->defaultOptionsByRegexp as $regexp => $defaultOptions) {
            if (preg_match("{{$regexp}}A", self::removeUserinfo($url))) {
                if (null === $e || $regexp !== $this->defaultRegexp) {
                    $options = self::mergeDefaultOptions($options, $defaultOptions, true);
                }
                break;
            }
        }

        // Transports must not follow the redirects of NoPrivateNetworkHttpClient, since each redirect target can have its own scope
        unset($options['extra']['pre_connect_max_redirects']);

        return $this->client->request($method, $url, $options);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return $this->client->stream($responses, $timeout);
    }

    public function reset(): void
    {
        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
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
