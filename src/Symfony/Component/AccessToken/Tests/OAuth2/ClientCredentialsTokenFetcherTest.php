<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\AccessToken\Tests\OAuth2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\AccessToken\Exception\TokenFetchException;
use Symfony\Component\AccessToken\Exception\TransientTokenFetchException;
use Symfony\Component\AccessToken\OAuth2\ClientCredentialsTokenFetcher;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NativeHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

class ClientCredentialsTokenFetcherTest extends TestCase
{
    private const string ENDPOINT = 'https://auth.example.com/token';

    public function testCanBeConstructedWithTheNativeHttpClient()
    {
        $this->expectNotToPerformAssertions();

        new ClientCredentialsTokenFetcher(new NativeHttpClient(), self::ENDPOINT, 'client', 'secret');
    }

    public function testFetchesWithAClientThatAcceptsOnlyStandardOptions()
    {
        $client = new class(new JsonMockResponse(['access_token' => 'issued', 'token_type' => 'Bearer'])) extends MockHttpClient {
            public function withOptions(array $options): static
            {
                if (array_diff_key($options, self::OPTIONS_DEFAULTS)) {
                    throw new TransportException('Unsupported HTTP client option.');
                }

                return parent::withOptions($options);
            }
        };
        $fetcher = new ClientCredentialsTokenFetcher($client, self::ENDPOINT, 'client', 'secret');

        $this->assertSame('issued', $fetcher->fetch()->getValue());
    }

    public function testFetchesWithCredentialsInTheFormBody()
    {
        $clock = new MockClock('2026-01-01 00:00:00 UTC');
        $client = new MockHttpClient(function (string $method, string $url, array $options): JsonMockResponse {
            $this->assertSame('POST', $method);
            $this->assertSame(self::ENDPOINT, $url);
            $this->assertSame(0, $options['max_redirects']);

            parse_str($options['body'], $body);
            $this->assertSame('client_credentials', $body['grant_type']);
            $this->assertSame('client', $body['client_id']);
            $this->assertSame('secret', $body['client_secret']);
            $this->assertSame('read', $body['scope']);
            $this->assertEmpty($options['normalized_headers']['authorization']);
            $this->assertNull($options['auth_ntlm'] ?? null);

            return new JsonMockResponse(['access_token' => 'issued', 'token_type' => 'Bearer', 'expires_in' => 120]);
        })->withOptions(['auth_ntlm' => ['fixture-user', 'fixture-secret']]);

        $token = new ClientCredentialsTokenFetcher($client, self::ENDPOINT, 'client', 'secret', 'read', false, $clock)->fetch();

        $this->assertSame('issued', $token->getValue());
        $this->assertEquals($clock->now()->modify('+120 seconds'), $token->expiresAt);
    }

    #[DataProvider('provideExpiredTokenLifetimes')]
    public function testRejectsAnExpiredToken(int $lifetime, int $responseDelay)
    {
        $clock = new MockClock('2026-01-01 00:00:00 UTC');
        $client = new MockHttpClient(static function () use ($clock, $lifetime, $responseDelay): JsonMockResponse {
            $clock->sleep($responseDelay);

            return new JsonMockResponse(['access_token' => 'issued', 'token_type' => 'Bearer', 'expires_in' => $lifetime]);
        });
        $fetcher = new ClientCredentialsTokenFetcher($client, self::ENDPOINT, 'client', 'secret', '', true, $clock);

        $this->expectException(TokenFetchException::class);
        $fetcher->fetch();
    }

    public static function provideExpiredTokenLifetimes(): iterable
    {
        yield 'zero lifetime' => [0, 0];
        yield 'response arrives at expiration' => [1, 1];
    }

    #[DataProvider('provideTokenEndpointFailures')]
    public function testClassifiesTokenEndpointFailuresWithoutExposingTheResponse(int $status, string $exceptionClass)
    {
        $client = new MockHttpClient(new JsonMockResponse(['error_description' => 'private details'], ['http_code' => $status]));
        $fetcher = new ClientCredentialsTokenFetcher($client, self::ENDPOINT, 'client', 'secret');

        try {
            $fetcher->fetch();
            $this->fail('An unsuccessful response must raise a token fetch exception.');
        } catch (TokenFetchException $e) {
            $this->assertSame($exceptionClass, $e::class);
            $this->assertSame($status, $e->getCode());
            $this->assertSame(\sprintf('The OAuth token endpoint returned HTTP %d.', $status), $e->getMessage());
        }
    }

    public static function provideTokenEndpointFailures(): iterable
    {
        yield 'authentication rejected' => [401, TokenFetchException::class];
        yield 'issuer unavailable' => [503, TransientTokenFetchException::class];
    }

    #[DataProvider('provideRetryAfterHeaders')]
    public function testReadsRetryAfter(string $header, ?string $expectedDate, string $now = '2026-01-01 00:00:00 UTC')
    {
        $clock = new MockClock($now);
        $client = new MockHttpClient(new JsonMockResponse([], ['http_code' => 429, 'response_headers' => ['Retry-After' => $header]]));
        $fetcher = new ClientCredentialsTokenFetcher($client, self::ENDPOINT, 'client', 'secret', '', true, $clock);

        try {
            $fetcher->fetch();
            $this->fail('A rate-limited response must raise a transient token fetch exception.');
        } catch (TransientTokenFetchException $e) {
            $this->assertEquals(null === $expectedDate ? null : new \DateTimeImmutable($expectedDate), $e->getRetryAfter());
        }
    }

    public static function provideRetryAfterHeaders(): iterable
    {
        $expectedDate = '2026-01-01 00:00:20 UTC';
        yield 'delay' => ['20', $expectedDate];
        yield 'IMF-fixdate' => ['Thu, 01 Jan 2026 00:00:20 GMT', $expectedDate];
        yield 'RFC 850' => ['Thursday, 01-Jan-26 00:00:20 GMT', $expectedDate];
        yield 'asctime' => ['Thu Jan  1 00:00:20 2026', $expectedDate];
        yield 'inconsistent weekday' => ['Fri, 01 Jan 2026 00:00:20 GMT', null];
        yield 'RFC 850 following century' => ['Thursday, 01-Jan-04 00:00:00 GMT', '2004-01-01 00:00:00 UTC', '1994-01-01 00:00:00 UTC'];
        yield 'RFC 850 exactly 50 years in the future' => ['Tuesday, 01-Jan-30 00:00:00 GMT', '2030-01-01 00:00:00 UTC', '1980-01-01 00:00:00 UTC'];
        yield 'RFC 850 more than 50 years in the future' => ['Thursday, 01-Jan-76 00:00:01 GMT', '1976-01-01 00:00:01 UTC', '2026-01-01 02:00:00 +02:00'];
    }
}
