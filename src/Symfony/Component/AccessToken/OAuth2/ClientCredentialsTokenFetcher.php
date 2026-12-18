<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken\OAuth2;

use Psr\Clock\ClockInterface;
use Symfony\Component\AccessToken\AccessToken;
use Symfony\Component\AccessToken\Exception\TokenFetchException;
use Symfony\Component\AccessToken\Exception\TransientTokenFetchException;
use Symfony\Component\AccessToken\TokenFetcherInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Fetches an OAuth 2.0 bearer token using the client credentials grant.
 */
final class ClientCredentialsTokenFetcher implements TokenFetcherInterface
{
    private readonly HttpClientInterface $client;
    private readonly string $tokenEndpoint;

    /**
     * @param HttpClientInterface $client        A client for the token endpoint that keeps credentials out of HTTP traces
     * @param string              $tokenEndpoint An absolute HTTPS URL or a root-relative path when a base URI is provided
     * @param string              $scope         A space-delimited list of scopes
     * @param bool                $useBasicAuth  Whether to send the client credentials using HTTP Basic authentication
     * @param string|null         $baseUri       An HTTPS base URI for a root-relative token endpoint
     */
    public function __construct(
        HttpClientInterface $client,
        string $tokenEndpoint,
        #[\SensitiveParameter] string $clientId,
        #[\SensitiveParameter] string $clientSecret,
        string $scope = '',
        bool $useBasicAuth = true,
        private readonly ?ClockInterface $clock = null,
        ?string $baseUri = null,
    ) {
        if (null !== $baseUri) {
            $parts = self::parseHttpsUrl($baseUri);
            if (!str_starts_with($tokenEndpoint, '/') || str_starts_with($tokenEndpoint, '//')) {
                throw new \InvalidArgumentException('The OAuth token endpoint must be a root-relative path when a base URI is configured.');
            }

            $tokenEndpoint = 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').$tokenEndpoint;
        }

        self::parseHttpsUrl($tokenEndpoint);
        $this->tokenEndpoint = $tokenEndpoint;

        $body = ['grant_type' => 'client_credentials'];
        if ('' !== $scope) {
            $body['scope'] = $scope;
        }

        try {
            $client = $client->withOptions(['auth_ntlm' => null]);
        } catch (TransportExceptionInterface) {
            // NTLM is a transport-specific option.
        }

        $options = ['auth_basic' => null, 'auth_bearer' => null];
        if ($useBasicAuth) {
            $options['auth_basic'] = [urlencode($clientId), urlencode($clientSecret)];
        } else {
            $body += ['client_id' => $clientId, 'client_secret' => $clientSecret];
        }

        $this->client = $client->withOptions($options + ['body' => $body]);
    }

    public function fetch(): AccessToken
    {
        $requestedAt = $this->clock?->now()->getTimestamp() ?? time();

        try {
            $response = $this->client->request('POST', $this->tokenEndpoint, [
                'headers' => [
                    'Accept' => 'application/json',
                    'Authorization' => [],
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'max_redirects' => 0,
                'verify_host' => true,
                'verify_peer' => true,
                'extra' => ['trace_content' => false],
            ]);
            $status = $response->getStatusCode();

            if (408 === $status || 429 === $status || $status >= 500) {
                $retryAfter = $this->parseRetryAfter($response->getHeaders(false)['retry-after'][0] ?? null);
                $response->cancel();

                throw new TransientTokenFetchException(\sprintf('The OAuth token endpoint returned HTTP %d.', $status), $status, null, $retryAfter);
            }

            if (200 !== $status) {
                $response->cancel();

                throw new TokenFetchException(\sprintf('The OAuth token endpoint returned HTTP %d.', $status), $status);
            }

            $payload = $response->toArray(false);
        } catch (DecodingExceptionInterface) {
            throw new TokenFetchException('The OAuth token endpoint returned an invalid JSON response.');
        } catch (TransportExceptionInterface) {
            throw new TransientTokenFetchException('The request to the OAuth token endpoint failed.');
        }

        $value = $payload['access_token'] ?? null;
        $type = $payload['token_type'] ?? null;
        if (!\is_string($value) || !preg_match('{\A[A-Za-z0-9._~+/-]+=*\z}', $value) || !\is_string($type) || 0 !== strcasecmp('Bearer', $type)) {
            throw new TokenFetchException('The OAuth token endpoint returned an invalid bearer token.');
        }

        if (!\array_key_exists('expires_in', $payload)) {
            return new AccessToken($value);
        }

        $lifetime = $payload['expires_in'];
        if (\is_string($lifetime) && preg_match('{\A[0-9]+\z}', $lifetime)) {
            $lifetime = filter_var(ltrim($lifetime, '0') ?: '0', \FILTER_VALIDATE_INT);
        }

        if (!\is_int($lifetime) || 0 >= $lifetime || $requestedAt > \PHP_INT_MAX - $lifetime) {
            throw new TokenFetchException('The OAuth token endpoint returned an invalid token lifetime.');
        }

        $expiresAt = $requestedAt + $lifetime;
        if ($expiresAt <= ($this->clock?->now()->getTimestamp() ?? time())) {
            throw new TokenFetchException('The OAuth token endpoint returned an expired access token.');
        }

        return new AccessToken($value, new \DateTimeImmutable('@'.$expiresAt));
    }

    private function parseRetryAfter(?string $value): ?\DateTimeImmutable
    {
        if (null === $value || str_contains($value, "\0")) {
            return null;
        }

        $value = trim($value);
        if (preg_match('{\A[0-9]+\z}', $value)) {
            $seconds = filter_var(ltrim($value, '0') ?: '0', \FILTER_VALIDATE_INT);
            $now = $this->clock?->now()->getTimestamp() ?? time();

            return false === $seconds || $now > \PHP_INT_MAX - $seconds ? null : new \DateTimeImmutable('@'.($now + $seconds));
        }

        $timezone = new \DateTimeZone('UTC');
        $cutoff = null;
        if (preg_match('{\A([a-z]{3}), (\d{2}) ([a-z]{3}) (\d{4}) (\d{2}:\d{2}:\d{2}) (?:GMT|UTC|\+0000)\z}i', $value, $matches)) {
            [, $weekday, $day, $month, $year, $time] = $matches;
        } elseif (preg_match('{\A([a-z]{6,9}), (\d{2})-([a-z]{3})-(\d{2}) (\d{2}:\d{2}:\d{2}) (?:GMT|UTC|\+0000)\z}i', $value, $matches)) {
            [, $weekday, $day, $month, $year, $time] = $matches;

            // Start with the century of the latest possible date for a two-digit year.
            $cutoff = ($this->clock?->now() ?? new \DateTimeImmutable('now', $timezone))->setTimezone($timezone)->modify('+50 years');
            $year = (int) $year + 100 * intdiv((int) $cutoff->format('Y'), 100);
        } elseif (preg_match('{\A([a-z]{3}) ([a-z]{3}) ([ \d]\d) (\d{2}:\d{2}:\d{2}) (\d{4})\z}i', $value, $matches)) {
            [, $weekday, $month, $day, $time, $year] = $matches;
        } else {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!j M Y H:i:s', \sprintf('%d %s %04d %s', $day, $month, $year, $time), $timezone);
        if (null !== $cutoff && false !== $date && $date > $cutoff) {
            $date = \DateTimeImmutable::createFromFormat('!j M Y H:i:s', \sprintf('%d %s %04d %s', $day, $month, $year - 100, $time), $timezone);
        }

        if (false === $date || false !== \DateTimeImmutable::getLastErrors() || 0 !== strcasecmp($weekday, $date->format(3 === \strlen($weekday) ? 'D' : 'l'))) {
            return null;
        }

        if (\PHP_INT_SIZE < 8) {
            $latestDate = new \DateTimeImmutable('@'.\PHP_INT_MAX);
            if ($date > $latestDate) {
                return $latestDate;
            }

            if ($date < new \DateTimeImmutable('@'.\PHP_INT_MIN)) {
                return null;
            }
        }

        return $date;
    }

    /**
     * @return array{host: string, port?: int}
     */
    private static function parseHttpsUrl(string $url): array
    {
        $parts = parse_url($url);
        if (!isset($parts['scheme'], $parts['host']) || 0 !== strcasecmp('https', $parts['scheme']) || isset($parts['user']) || isset($parts['fragment']) || str_contains($url, '\\') || !filter_var($url, \FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('OAuth token endpoints and base URIs must use HTTPS and cannot contain user information or a fragment.');
        }

        $authority = ['host' => $parts['host']];
        if (isset($parts['port'])) {
            $authority['port'] = $parts['port'];
        }

        return $authority;
    }
}
