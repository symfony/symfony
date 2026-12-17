<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Authenticator\Oidc;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcJwks;
use Symfony\Contracts\Cache\ItemInterface;

class OidcJwksTest extends TestCase
{
    #[DataProvider('getKeyUsages')]
    public function testFromResponseKeepsTheKeysUsableForSignature(array $jwk, bool $strict, bool $lax)
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => [['kid' => 'other', 'use' => 'sig'], $jwk]])))
            ->request('GET', 'https://provider.example.com/jwks');

        [$keys] = OidcJwks::fromResponse($response, true);
        $this->assertSame($strict, \in_array($jwk, $keys, true), 'strict mode');

        $response = (new MockHttpClient(new JsonMockResponse(['keys' => [['kid' => 'other', 'use' => 'sig'], $jwk]])))
            ->request('GET', 'https://provider.example.com/jwks');

        [$keys] = OidcJwks::fromResponse($response, false);
        $this->assertSame($lax, \in_array($jwk, $keys, true), 'lax mode');
    }

    /**
     * The very filtering the "oidc" access token handler applies.
     *
     * Both OIDC entry points then accept the same key material.
     */
    public static function getKeyUsages(): iterable
    {
        yield 'use=sig' => [['kid' => 'k', 'kty' => 'EC', 'use' => 'sig'], true, true];
        yield 'use=enc' => [['kid' => 'k', 'kty' => 'EC', 'use' => 'enc'], false, false];
        yield 'no usage at all' => [['kid' => 'k', 'kty' => 'EC'], false, true];
        yield 'key_ops=verify' => [['kid' => 'k', 'kty' => 'EC', 'key_ops' => ['verify']], true, true];
        yield 'key_ops=sign' => [['kid' => 'k', 'kty' => 'EC', 'key_ops' => ['sign']], true, true];
        yield 'key_ops=encrypt' => [['kid' => 'k', 'kty' => 'EC', 'key_ops' => ['encrypt']], false, false];
        yield 'key_ops=encrypt+verify' => [['kid' => 'k', 'kty' => 'EC', 'key_ops' => ['encrypt', 'verify']], true, true];
    }

    #[DataProvider('getMalformedKeys')]
    public function testFromResponseDropsTheKeysJwkSetCannotLoad(array $malformedKey, bool $strict)
    {
        // a valid key sits next to the malformed one, and is the only one kept
        $validKey = ['kid' => 'k', 'kty' => 'EC', 'use' => 'sig'];
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => [$malformedKey, $validKey]])))
            ->request('GET', 'https://provider.example.com/jwks');

        [$keys] = OidcJwks::fromResponse($response, $strict);

        $this->assertSame([$validKey], $keys);
    }

    /**
     * Entries that make JWKSet::createFromKeyData() throw.
     *
     * Those are no "kty", a "kty" that is not a non-empty string, or a "kid" that is not a
     * string.
     */
    public static function getMalformedKeys(): iterable
    {
        foreach ([true, false] as $strict) {
            $mode = $strict ? 'strict' : 'lax';

            yield "no kty ($mode)" => [['kid' => 'k', 'use' => 'sig'], $strict];
            yield "non-string kty ($mode)" => [['kid' => 'k', 'kty' => 123, 'use' => 'sig'], $strict];
            yield "empty kty ($mode)" => [['kid' => 'k', 'kty' => '', 'use' => 'sig'], $strict];
            yield "array kid ($mode)" => [['kid' => ['not', 'a', 'string'], 'kty' => 'EC', 'use' => 'sig'], $strict];
        }
    }

    public function testFromResponseRejectsAnOversizedJwks()
    {
        $response = (new MockHttpClient(new MockResponse('{"keys": ["'.str_repeat('a', 1024 * 1024).'"]}')))
            ->request('GET', 'https://provider.example.com/jwks');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The OIDC provider JWKS exceeds the maximum size of 1 MiB.');

        OidcJwks::fromResponse($response);
    }

    public function testFromResponseIgnoresKeysThatAreNotObjects()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => ['garbage', ['kid' => 'k', 'kty' => 'EC', 'use' => 'sig']]])))
            ->request('GET', 'https://provider.example.com/jwks');

        [$keys] = OidcJwks::fromResponse($response);

        $this->assertSame([['kid' => 'k', 'kty' => 'EC', 'use' => 'sig']], $keys);
    }

    public function testFromResponseReadsTheProviderMaxAge()
    {
        $response = (new MockHttpClient(new JsonMockResponse(
            ['keys' => [['kid' => 'sig-key', 'kty' => 'EC', 'use' => 'sig']]],
            ['response_headers' => ['cache-control' => 'public, max-age=600']],
        )))->request('GET', 'https://provider.example.com/jwks');

        [$keys, $ttl] = OidcJwks::fromResponse($response);

        $this->assertSame([['kid' => 'sig-key', 'kty' => 'EC', 'use' => 'sig']], $keys);
        $this->assertSame(600, $ttl);
    }

    public function testFromResponseReturnsNullTtlWithoutCacheHeaders()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => []])))
            ->request('GET', 'https://provider.example.com/jwks');

        [$keys, $ttl] = OidcJwks::fromResponse($response);

        $this->assertSame([], $keys);
        $this->assertNull($ttl);
    }

    public function testFromResponseReadsTheLifetimeOfExpiresFromDate()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => []], ['response_headers' => [
            'date' => 'Sat, 01 Jan 2000 00:00:00 GMT',
            'expires' => 'Sat, 01 Jan 2000 00:10:00 GMT',
        ]])))->request('GET', 'https://provider.example.com/jwks');

        [, $ttl] = OidcJwks::fromResponse($response, true, new MockClock('2000-01-01 00:02:00 UTC'));

        $this->assertSame(480, $ttl);
    }

    public function testFromResponseSubtractsTheAgeOfTheResponse()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => []], ['response_headers' => [
            'cache-control' => 'max-age=600',
            'age' => '200',
        ]])))->request('GET', 'https://provider.example.com/jwks');

        [, $ttl] = OidcJwks::fromResponse($response, true, new MockClock('2000-01-01 00:00:00 UTC'));

        $this->assertSame(400, $ttl);
    }

    public function testFromResponseReadsTheAgeOfTheResponseFromItsDate()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => []], ['response_headers' => [
            'date' => 'Sat, 01 Jan 2000 00:00:00 GMT',
            'cache-control' => 'max-age=600',
            'age' => '60',
        ]])))->request('GET', 'https://provider.example.com/jwks');

        [, $ttl] = OidcJwks::fromResponse($response, true, new MockClock('2000-01-01 00:05:00 UTC'));

        $this->assertSame(300, $ttl);
    }

    public function testFromResponseReturnsNullTtlWhenTheResponseIsStale()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => []], ['response_headers' => [
            'date' => 'Sat, 01 Jan 2000 00:00:00 GMT',
            'expires' => 'Sat, 01 Jan 2000 00:10:00 GMT',
        ]])))->request('GET', 'https://provider.example.com/jwks');

        [, $ttl] = OidcJwks::fromResponse($response, true, new MockClock('2030-01-01 00:00:00 UTC'));

        $this->assertNull($ttl);
    }

    public function testFromResponseReadsExpiresOnTheClockWithoutDate()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => []], ['response_headers' => ['expires' => 'Sat, 01 Jan 2000 00:10:00 GMT']])))
            ->request('GET', 'https://provider.example.com/jwks');

        [, $ttl] = OidcJwks::fromResponse($response, true, new MockClock('2000-01-01 00:00:00 UTC'));

        $this->assertSame(600, $ttl);
    }

    public function testFromResponseReturnsNullTtlWhenExpiresIsNotAfterDate()
    {
        $response = (new MockHttpClient(new JsonMockResponse(['keys' => []], ['response_headers' => [
            'date' => 'Sat, 01 Jan 2000 00:10:00 GMT',
            'expires' => 'Sat, 01 Jan 2000 00:10:00 GMT',
        ]])))->request('GET', 'https://provider.example.com/jwks');

        [, $ttl] = OidcJwks::fromResponse($response, true, new MockClock('2000-01-01 00:00:00 UTC'));

        $this->assertNull($ttl);
    }

    public function testFetchKeysAppliesProviderTtlToCacheItem()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(
            ['keys' => [['kid' => 'sig-key', 'kty' => 'EC', 'use' => 'sig']]],
            ['response_headers' => ['cache-control' => 'max-age=120']],
        ));

        $item = $this->createMock(ItemInterface::class);
        $item->expects($this->once())->method('expiresAfter')->with(120);

        $keys = OidcJwks::fetchKeys($httpClient, 'https://provider.example.com/jwks', $item);

        $this->assertSame([['kid' => 'sig-key', 'kty' => 'EC', 'use' => 'sig']], $keys);
    }

    public function testFetchKeysCapsTheProviderTtl()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(
            ['keys' => []],
            ['response_headers' => ['cache-control' => 'max-age=31536000']],
        ));

        $item = $this->createMock(ItemInterface::class);
        // 30 days, and not the year the provider advertises
        $item->expects($this->once())->method('expiresAfter')->with(30 * 24 * 60 * 60);

        OidcJwks::fetchKeys($httpClient, 'https://provider.example.com/jwks', $item);
    }

    public function testFetchKeysFallsBackToDefaultTtl()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['keys' => []]));

        $item = $this->createMock(ItemInterface::class);
        $item->expects($this->once())->method('expiresAfter')->with(3600);

        OidcJwks::fetchKeys($httpClient, 'https://provider.example.com/jwks', $item);
    }

    public function testFetchKeysDoesNotFollowRedirects()
    {
        $response = new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => 'https://other.example.com/jwks']]);
        $httpClient = new MockHttpClient($response);

        $item = $this->createMock(ItemInterface::class);
        $item->expects($this->never())->method('expiresAfter');

        try {
            OidcJwks::fetchKeys($httpClient, 'https://provider.example.com/jwks', $item);
            $this->fail('An AuthenticationException should have been thrown.');
        } catch (AuthenticationException) {
        }

        $this->assertSame(0, $response->getRequestOptions()['max_redirects'] ?? null);
    }

    public function testFetchKeysIsUsableAsACacheCallback()
    {
        $httpClient = new MockHttpClient(new JsonMockResponse(['keys' => [['kid' => 'sig-key', 'kty' => 'EC', 'use' => 'sig']]]));
        $cache = new ArrayAdapter();

        $keys = $cache->get('jwks', static fn (ItemInterface $item): array => OidcJwks::fetchKeys($httpClient, 'https://provider.example.com/jwks', $item));

        $this->assertSame([['kid' => 'sig-key', 'kty' => 'EC', 'use' => 'sig']], $keys);
    }
}
