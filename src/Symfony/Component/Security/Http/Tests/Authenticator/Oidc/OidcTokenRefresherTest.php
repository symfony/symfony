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

use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Signature\Algorithm\ES256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PhpUnit\ClockMock;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClient;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcIdToken;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcSignatureVerifier;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcTokenRefresher;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Exception\OidcInvalidGrantException;
use Symfony\Component\Security\Http\OAuth2\ClientAuthentication\ClientSecretPost;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Component\Security\Http\Tests\Fixtures\RecordingLockStore;

class OidcTokenRefresherTest extends TestCase
{
    private MockClock $clock;
    private OidcDiscovery $discovery;

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-09-06 12:00:00');
        $this->discovery = new OidcDiscovery(
            new MockHttpClient(static fn (): MockResponse => new JsonMockResponse([
                'issuer' => 'https://provider.example.com',
                'token_endpoint' => 'https://provider.example.com/token',
                'jwks_uri' => 'https://provider.example.com/jwks',
            ])),
            new ArrayAdapter(),
            'https://provider.example.com/.well-known/openid-configuration',
        );
    }

    public function testRefreshIfNeededLeavesAValidAccessTokenAlone()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456']));
        $token = $this->createToken(['oauth2_access_token_expires_at' => $this->clock->now()->getTimestamp() + 300]);

        $this->assertFalse($refresher->refreshIfNeeded($token));
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
    }

    public function testRefreshIfNeededDoesNothingWithoutARefreshToken()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456']));
        $token = $this->createToken([
            'oauth2_refresh_token' => null,
            'oauth2_access_token_expires_at' => $this->clock->now()->getTimestamp() - 1,
        ]);

        $this->assertFalse($refresher->refreshIfNeeded($token));
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
    }

    public function testRefreshIfNeededDoesNothingWithoutAKnownExpiry()
    {
        // RFC 6749 Section 5.1 makes "expires_in" optional: nothing then says the access
        // token went stale, so renewing it on every request would be the only alternative
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456']));
        $token = $this->createToken(['oauth2_access_token_expires_at' => null]);

        $this->assertFalse($refresher->refreshIfNeeded($token));
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
    }

    public function testRefreshIfNeededRenewsWithinTheLeeway()
    {
        // the access token is handed to a downstream call, which must not receive one
        // expiring while it is in flight
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456', 'expires_in' => 300]), leeway: 30);
        $token = $this->createToken(['oauth2_access_token_expires_at' => $this->clock->now()->getTimestamp() + 29]);

        $this->assertTrue($refresher->refreshIfNeeded($token));
        $this->assertSame('access-456', $token->getAttribute('oauth2_access_token'));
        $this->assertSame($this->clock->now()->getTimestamp() + 300, $token->getAttribute('oauth2_access_token_expires_at'));
    }

    #[Group('time-sensitive')]
    public function testRefreshIfNeededReadsTheTimeWithoutAClock()
    {
        ClockMock::withClockMock($this->clock->now()->getTimestamp());

        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456', 'expires_in' => 300]), withClock: false);
        $token = $this->createToken(['oauth2_access_token_expires_at' => $this->clock->now()->getTimestamp() + 29]);

        $this->assertTrue($refresher->refreshIfNeeded($token));
        $this->assertSame($this->clock->now()->getTimestamp() + 300, $token->getAttribute('oauth2_access_token_expires_at'));
    }

    public function testRefreshStoresARotatedRefreshToken()
    {
        $mockResponse = new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300]);
        $refresher = $this->createRefresher($mockResponse);
        $token = $this->createToken();

        $refresher->refresh($token);

        parse_str($mockResponse->getRequestOptions()['body'], $body);
        $this->assertSame('refresh-123', $body['refresh_token']);
        $this->assertSame('refresh-456', $token->getAttribute('oauth2_refresh_token'));
    }

    public function testRefreshKeepsThePreviousRefreshTokenWhenTheProviderRotatesNone()
    {
        // RFC 6749 Section 6: issuing a new refresh token is a MAY, and the previous one
        // stays usable until the provider replaces it
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456', 'expires_in' => 300]));
        $token = $this->createToken();

        $refresher->refresh($token);

        $this->assertSame('refresh-123', $token->getAttribute('oauth2_refresh_token'));
    }

    public function testRefreshClearsTheExpiryWhenTheProviderReportsNone()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456']));
        $token = $this->createToken(['oauth2_access_token_expires_at' => $this->clock->now()->getTimestamp() - 1]);

        $refresher->refresh($token);

        $this->assertSame('access-456', $token->getAttribute('oauth2_access_token'));
        $this->assertNull($token->getAttribute('oauth2_access_token_expires_at'));
    }

    public function testRefreshStoresARefreshedIdToken()
    {
        $refreshedIdToken = $this->buildIdToken();
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456', 'id_token' => $refreshedIdToken]));
        $token = $this->createToken();

        $refresher->refresh($token);

        $this->assertSame($refreshedIdToken, $token->getAttribute('oidc_id_token'));
    }

    public function testRefreshKeepsThePreviousIdTokenWhenTheProviderReturnsNone()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456']));
        $token = $this->createToken();
        $previousIdToken = $token->getAttribute('oidc_id_token');

        $refresher->refresh($token);

        $this->assertSame($previousIdToken, $token->getAttribute('oidc_id_token'));
    }

    public function testRefreshStoresTheSidOfARefreshedIdToken()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456', 'id_token' => $this->buildIdToken(['sid' => 'session-43'])]));
        $token = $this->createToken(['oidc_sid' => 'session-42']);

        $refresher->refresh($token);

        $this->assertSame('session-43', $token->getAttribute('oidc_sid'));
    }

    public function testRefreshKeepsThePreviousSidWhenTheRefreshedIdTokenCarriesNone()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456', 'id_token' => $this->buildIdToken()]));
        $token = $this->createToken(['oidc_sid' => 'session-42']);

        $refresher->refresh($token);

        $this->assertSame('session-42', $token->getAttribute('oidc_sid'));
    }

    public function testRefreshRejectsARefreshedIdTokenOfAnotherSubject()
    {
        // OIDC Core 1.0 Section 12.2: the refreshed ID token describes the very same
        // authentication, so a different "sub" would silently switch the logged-in user
        $refresher = $this->createRefresher(new JsonMockResponse([
            'access_token' => 'access-456',
            'id_token' => $this->buildIdToken(['sub' => 'user-99']),
        ]));
        $token = $this->createToken();

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The "sub" claim of the refreshed ID token does not match');

        $refresher->refresh($token);
    }

    /**
     * Without the original ID token there is nothing to bind the refreshed one to.
     *
     * Nothing then says it still describes the user this security token authenticated.
     */
    public function testRefreshRejectsARefreshedIdTokenWithNothingToBindItTo()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456', 'id_token' => $this->buildIdToken()]));
        $token = $this->createToken(['oidc_id_token' => null]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('carries no OIDC ID token to compare the refreshed one against');

        $refresher->refresh($token);
    }

    public function testRefreshRejectsARefreshedIdTokenOfAnotherIssuer()
    {
        $refresher = $this->createRefresher(new JsonMockResponse([
            'access_token' => 'access-456',
            'id_token' => $this->buildIdToken(['iss' => 'https://evil.example.com']),
        ]));
        $token = $this->createToken();

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid ID token');

        $refresher->refresh($token);
    }

    public function testRefreshDoesNotStoreAnythingWhenTheRefreshedIdTokenIsRejected()
    {
        $refresher = $this->createRefresher(new JsonMockResponse([
            'access_token' => 'access-456',
            'refresh_token' => 'refresh-456',
            'id_token' => $this->buildIdToken(['sub' => 'user-99']),
        ]));
        $token = $this->createToken();

        try {
            $refresher->refresh($token);
            $this->fail(\sprintf('Expected an "%s" to be thrown.', AuthenticationException::class));
        } catch (AuthenticationException) {
        }

        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-123', $token->getAttribute('oauth2_refresh_token'));
    }

    public function testRefreshVerifiesTheSignatureOfARefreshedIdToken()
    {
        $refresher = $this->createRefresher(
            new JsonMockResponse(['access_token' => 'access-456', 'id_token' => $this->buildForgedIdToken()]),
            signatureVerifier: $this->createSignatureVerifier(),
        );
        $token = $this->createToken();

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('signature');

        $refresher->refresh($token);
    }

    public function testRefreshAcceptsASignedRefreshedIdToken()
    {
        $refreshedIdToken = $this->buildSignedIdToken();
        $refresher = $this->createRefresher(
            new JsonMockResponse(['access_token' => 'access-456', 'id_token' => $refreshedIdToken]),
            signatureVerifier: $this->createSignatureVerifier(),
        );
        $token = $this->createToken();

        $refresher->refresh($token);

        $this->assertSame($refreshedIdToken, $token->getAttribute('oidc_id_token'));
    }

    public function testRefreshThrowsWithoutARefreshToken()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['access_token' => 'access-456']));
        $token = $this->createToken(['oauth2_refresh_token' => null]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('carries no OIDC refresh token');

        $refresher->refresh($token);
    }

    public function testRefreshRejectsAResponseWithoutAnAccessToken()
    {
        $refresher = $this->createRefresher(new JsonMockResponse(['token_type' => 'Bearer']));
        $token = $this->createToken();

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('does not contain a valid "access_token"');

        $refresher->refresh($token);
    }

    public function testRefreshIfNeededIgnoresTheTokenOfAnotherFirewall()
    {
        $httpClient = new MockHttpClient(static fn () => throw new \LogicException('The token endpoint must not be called.'));
        $refresher = new OidcTokenRefresher(
            new OidcClient($httpClient, $this->discovery, 'test-client-id', new ClientSecretPost('test-client-secret')),
            $this->discovery,
            new OidcIdToken($this->clock),
            'test-client-id',
            clock: $this->clock,
            firewallName: 'admin',
        );
        $token = $this->createToken();

        $this->assertFalse($refresher->refreshIfNeeded($token));
        $this->assertSame(0, $httpClient->getRequestsCount());
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
    }

    public function testRefreshRejectsTheTokenOfAnotherFirewall()
    {
        $httpClient = new MockHttpClient(static fn () => throw new \LogicException('The token endpoint must not be called.'));
        $refresher = new OidcTokenRefresher(
            new OidcClient($httpClient, $this->discovery, 'test-client-id', new ClientSecretPost('test-client-secret')),
            $this->discovery,
            new OidcIdToken($this->clock),
            'test-client-id',
            clock: $this->clock,
            firewallName: 'admin',
        );

        try {
            $refresher->refresh($this->createToken());
            $this->fail('An AuthenticationException should have been thrown.');
        } catch (AuthenticationException $e) {
            $this->assertNotInstanceOf(OidcInvalidGrantException::class, $e);
            $this->assertStringContainsString('"main" firewall', $e->getMessage());
        }

        $this->assertSame(0, $httpClient->getRequestsCount());
    }

    public function testRefreshIfNeededRenewsTheTokenOfItsFirewall()
    {
        $refresher = new OidcTokenRefresher(
            new OidcClient(new MockHttpClient(new JsonMockResponse(['access_token' => 'access-456', 'expires_in' => 300])), $this->discovery, 'test-client-id', new ClientSecretPost('test-client-secret')),
            $this->discovery,
            new OidcIdToken($this->clock),
            'test-client-id',
            clock: $this->clock,
            firewallName: 'main',
        );
        $token = $this->createToken();

        $this->assertTrue($refresher->refreshIfNeeded($token));
        $this->assertSame('access-456', $token->getAttribute('oauth2_access_token'));
    }

    public function testConcurrentRequestsRenewTheRefreshTokenOnce()
    {
        $httpClient = new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300, 'id_token' => $this->buildIdToken(['sid' => 'session-43'])])]);
        $pool = $this->createPool();
        $first = $this->createToken();
        $second = $this->createToken();
        $renewedAt = $this->clock->now()->getTimestamp();

        $this->createSharingRefresher($httpClient, $pool, new LockFactory(new RecordingLockStore()))->refresh($first);
        $this->clock->sleep(10);
        $this->createSharingRefresher($httpClient, $pool, new LockFactory(new RecordingLockStore()))->refresh($second);

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('access-456', $second->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-456', $second->getAttribute('oauth2_refresh_token'));
        $this->assertSame($renewedAt + 300, $second->getAttribute('oauth2_access_token_expires_at'));
        $this->assertSame(serialize($first), serialize($second));
    }

    /**
     * A request waiting for the lock finds the response the request holding it kept meanwhile.
     */
    public function testThePoolIsReadOnceTheLockIsAcquired()
    {
        $httpClient = new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]);
        $pool = $this->createPool();
        $first = $this->createToken();
        $second = $this->createToken();
        $firstRefresher = $this->createSharingRefresher($httpClient, $pool);
        $lockFactory = new LockFactory(new RecordingLockStore(static function () use ($firstRefresher, $first): void {
            $firstRefresher->refresh($first);
        }));

        $this->createSharingRefresher($httpClient, $pool, $lockFactory)->refresh($second);

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('refresh-456', $first->getAttribute('oauth2_refresh_token'));
        $this->assertSame(serialize($first), serialize($second));
    }

    /**
     * Without a pool, nothing is shared and each request calls the provider, as before.
     */
    #[DataProvider('provideResponsesRotatingNothing')]
    public function testAResponseThatDoesNotRotateTheRefreshTokenIsNotKept(array $response)
    {
        $pool = $this->createPool();
        $httpClient = new MockHttpClient([new JsonMockResponse($response), new JsonMockResponse(['access_token' => 'access-789', 'expires_in' => 300])]);
        $refresher = $this->createSharingRefresher($httpClient, $pool);
        $token = $this->createToken();

        $refresher->refresh($token);
        $refresher->refresh($token);

        $this->assertSame([], array_filter($pool->getValues()));
        $this->assertSame(2, $httpClient->getRequestsCount());
        $this->assertSame('access-789', $token->getAttribute('oauth2_access_token'));
    }

    public static function provideResponsesRotatingNothing(): iterable
    {
        yield 'no refresh token' => [['access_token' => 'access-456', 'expires_in' => 300]];
        yield 'the same refresh token' => [['access_token' => 'access-456', 'refresh_token' => 'refresh-123', 'expires_in' => 300]];
        yield 'an empty refresh token' => [['access_token' => 'access-456', 'refresh_token' => '', 'expires_in' => 300]];
    }

    public function testWithoutAPoolEachRequestCallsTheProvider()
    {
        $httpClient = new MockHttpClient([
            new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300]),
            new JsonMockResponse(['access_token' => 'access-789', 'refresh_token' => 'refresh-789', 'expires_in' => 300]),
        ]);
        $first = $this->createToken();
        $second = $this->createToken();

        $this->createSharingRefresher($httpClient, null)->refresh($first);
        $this->createSharingRefresher($httpClient, null)->refresh($second);

        $this->assertSame(2, $httpClient->getRequestsCount());
        $this->assertSame('access-789', $second->getAttribute('oauth2_access_token'));
    }

    /**
     * The security token ends up the same, byte for byte, whether the response is shared or not.
     */
    public function testASharedRenewalStoresWhatAPlainOneStores()
    {
        $response = ['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300, 'id_token' => $this->buildIdToken(['sid' => 'session-43'])];
        $plain = $this->createToken(['oidc_sid' => 'session-42']);
        $shared = $this->createToken(['oidc_sid' => 'session-42']);
        $reused = $this->createToken(['oidc_sid' => 'session-42']);
        $pool = $this->createPool();

        $this->createRefresher(new JsonMockResponse($response))->refresh($plain);
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse($response)]), $pool, new LockFactory(new RecordingLockStore()))->refresh($shared);
        $this->createSharingRefresher(new MockHttpClient([]), $pool, new LockFactory(new RecordingLockStore()))->refresh($reused);

        $this->assertSame(serialize($plain), serialize($shared));
        $this->assertSame(serialize($plain), serialize($reused));
    }

    public function testTheReusedIdTokenIsValidatedAgain()
    {
        $httpClient = new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'id_token' => $this->buildIdToken(['exp' => $this->clock->now()->getTimestamp() + 20])])]);
        $pool = $this->createPool();
        $this->createSharingRefresher($httpClient, $pool)->refresh($this->createToken());
        $this->clock->sleep(30);
        $token = $this->createToken();

        try {
            $this->createSharingRefresher($httpClient, $pool)->refresh($token);
            $this->fail(\sprintf('Expected an "%s" to be thrown.', AuthenticationException::class));
        } catch (AuthenticationException $e) {
            $this->assertStringContainsString('Invalid ID token', $e->getMessage());
        }

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-123', $token->getAttribute('oauth2_refresh_token'));
    }

    public function testAReusedResponseOfAnotherSubjectIsRefused()
    {
        $httpClient = new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'id_token' => $this->buildIdToken()])]);
        $pool = $this->createPool();
        $this->createSharingRefresher($httpClient, $pool)->refresh($this->createToken());
        $token = $this->createToken(['oidc_id_token' => $this->buildIdToken(['sub' => 'user-99'])]);

        try {
            $this->createSharingRefresher($httpClient, $pool)->refresh($token);
            $this->fail(\sprintf('Expected an "%s" to be thrown.', AuthenticationException::class));
        } catch (AuthenticationException $e) {
            $this->assertStringContainsString('The "sub" claim of the refreshed ID token does not match', $e->getMessage());
        }

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-123', $token->getAttribute('oauth2_refresh_token'));
    }

    public function testNoTokenIsKeptInClear()
    {
        $idToken = $this->buildIdToken();
        $pool = $this->createPool();
        $store = new RecordingLockStore();

        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300, 'id_token' => $idToken])]), $pool, new LockFactory($store))->refresh($this->createToken());

        $names = array_keys(array_filter($pool->getValues()));
        $this->assertCount(1, $names);
        $this->assertCount(2, $store->events);
        $kept = $names[0]."\n".$pool->getItem($names[0])->get()."\n".implode("\n", $store->events);
        foreach (['refresh-123', 'refresh-456', 'access-456', $idToken, 'access_token', 'user-42'] as $secret) {
            $this->assertStringNotContainsString($secret, $kept);
        }
    }

    /**
     * The entry is the IV, the tag and the AES-256-GCM ciphertext of the response and of when it was received.
     *
     * Its key and its name are derived from the refresh token with HKDF-SHA-256 under two "info",
     * the lock is named like the entry, and the firewall and the client are the additional data.
     */
    public function testTheEntryFormat()
    {
        $idToken = $this->buildIdToken();
        $pool = $this->createPool();
        $store = new RecordingLockStore();

        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'token_type' => 'Bearer', 'refresh_token' => 'refresh-456', 'expires_in' => 300, 'id_token' => $idToken])]), $pool, new LockFactory($store))->refresh($this->createToken());

        $name = bin2hex(hash_hkdf('sha256', 'refresh-123', 16, 'Symfony OidcTokenRefresher response name'));
        $this->assertSame(['oidc_token_refresh.'.$name], array_keys($pool->getValues()));
        $this->assertSame(['save oidc_token_refresh_lock.'.$name, 'delete oidc_token_refresh_lock.'.$name], $store->events);

        $entry = $pool->getItem('oidc_token_refresh.'.$name)->get();
        $plaintext = openssl_decrypt(substr($entry, 28), 'aes-256-gcm', hash_hkdf('sha256', 'refresh-123', 32, 'Symfony OidcTokenRefresher response key'), \OPENSSL_RAW_DATA, substr($entry, 0, 12), substr($entry, 12, 16), pack('Na4a*', 4, 'main', 'test-client-id'));

        $this->assertSame([
            'issued_at' => $this->clock->now()->getTimestamp(),
            'response' => ['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300, 'id_token' => $idToken],
        ], json_decode($plaintext, true));
    }

    public function testEachEntryHasARandomIv()
    {
        $response = ['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300];
        $firstPool = $this->createPool();
        $secondPool = $this->createPool();

        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse($response)]), $firstPool)->refresh($this->createToken());
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse($response)]), $secondPool)->refresh($this->createToken());

        $first = $firstPool->getItem(array_key_first($firstPool->getValues()))->get();
        $second = $secondPool->getItem(array_key_first($secondPool->getValues()))->get();
        $this->assertSame(\strlen($first), \strlen($second));
        $this->assertNotSame(substr($first, 0, 12), substr($second, 0, 12));
    }

    #[DataProvider('provideAlteredEntries')]
    public function testAnAlteredEntryIsIgnored(\Closure $alter)
    {
        $pool = $this->createPool();
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), $pool)->refresh($this->createToken());
        $name = array_key_first($pool->getValues());
        $pool->save($pool->getItem($name)->set($alter($pool->getItem($name)->get())));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Ignored an unreadable OIDC token response kept by a concurrent request.');
        $httpClient = new MockHttpClient([new JsonMockResponse(['access_token' => 'access-789', 'refresh_token' => 'refresh-789', 'expires_in' => 300])]);
        $token = $this->createToken();

        $this->createSharingRefresher($httpClient, $pool, null, $logger)->refresh($token);

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('access-789', $token->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-789', $token->getAttribute('oauth2_refresh_token'));
    }

    public static function provideAlteredEntries(): iterable
    {
        yield 'a flipped IV bit' => [static fn (string $entry): string => substr_replace($entry, $entry[0] ^ "\x01", 0, 1)];
        yield 'a flipped tag bit' => [static fn (string $entry): string => substr_replace($entry, $entry[12] ^ "\x01", 12, 1)];
        yield 'a flipped ciphertext bit' => [static fn (string $entry): string => substr_replace($entry, $entry[-1] ^ "\x01", -1, 1)];
        yield 'a truncated tag' => [static fn (string $entry): string => substr($entry, 0, 20)];
        yield 'a value in clear' => [static fn (string $entry): array => ['issued_at' => 0, 'response' => ['access_token' => 'forged']]];
        yield 'an encrypted JSON string' => [static fn (string $entry): string => self::encryptEntry('"forged"')];
        yield 'an encrypted JSON list' => [static fn (string $entry): string => self::encryptEntry('[0, {"access_token": "forged"}]')];
        yield 'an encrypted response without issued_at' => [static fn (string $entry): string => self::encryptEntry('{"response": {"access_token": "forged"}}')];
        yield 'an encrypted response that is not an object' => [static fn (string $entry): string => self::encryptEntry('{"issued_at": 0, "response": "forged"}')];
    }

    public function testAWellFormedEntryIsApplied()
    {
        $pool = $this->createPool();
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), $pool)->refresh($this->createToken());
        $name = array_key_first($pool->getValues());
        $pool->save($pool->getItem($name)->set(self::encryptEntry(json_encode(['issued_at' => $this->clock->now()->getTimestamp(), 'response' => ['access_token' => 'access-kept', 'refresh_token' => 'refresh-kept', 'expires_in' => 300]]))));
        $httpClient = new MockHttpClient([]);
        $token = $this->createToken();

        $this->createSharingRefresher($httpClient, $pool)->refresh($token);

        $this->assertSame(0, $httpClient->getRequestsCount());
        $this->assertSame('access-kept', $token->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-kept', $token->getAttribute('oauth2_refresh_token'));
    }

    public function testAnUnreadableEntryIsDeleted()
    {
        $pool = $this->createPool();
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), $pool)->refresh($this->createToken());
        $name = array_key_first($pool->getValues());
        $pool->save($pool->getItem($name)->set(substr($pool->getItem($name)->get(), 0, -1)));

        try {
            $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 400])]), $pool)->refresh($this->createToken());
            $this->fail(\sprintf('Expected an "%s" to be thrown.', OidcInvalidGrantException::class));
        } catch (OidcInvalidGrantException) {
        }

        $this->assertSame([], array_filter($pool->getValues()));
    }

    public function testAnEntryKeptForAnotherRefreshTokenIsIgnored()
    {
        $pool = $this->createPool();
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), $pool)->refresh($this->createToken());
        $entry = $pool->getItem(array_key_first($pool->getValues()))->get();
        $scratchPool = $this->createPool();
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-000', 'refresh_token' => 'refresh-000'])]), $scratchPool)->refresh($this->createToken(['oauth2_refresh_token' => 'refresh-999']));
        $pool->save($pool->getItem(array_key_first($scratchPool->getValues()))->set($entry));
        $httpClient = new MockHttpClient([new JsonMockResponse(['access_token' => 'access-789', 'refresh_token' => 'refresh-789', 'expires_in' => 300])]);
        $token = $this->createToken(['oauth2_refresh_token' => 'refresh-999']);

        $this->createSharingRefresher($httpClient, $pool)->refresh($token);

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('access-789', $token->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-789', $token->getAttribute('oauth2_refresh_token'));
    }

    #[DataProvider('provideOtherClients')]
    public function testAnEntryKeptForAnotherClientIsIgnored(string $clientId, ?string $firewallName)
    {
        $pool = $this->createPool();
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), $pool)->refresh($this->createToken());
        $httpClient = new MockHttpClient([new JsonMockResponse(['access_token' => 'access-789', 'refresh_token' => 'refresh-789', 'expires_in' => 300])]);
        $token = $this->createToken();

        $this->createSharingRefresher($httpClient, $pool, null, null, $clientId, $firewallName)->refresh($token);

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('access-789', $token->getAttribute('oauth2_access_token'));
    }

    public static function provideOtherClients(): iterable
    {
        yield 'another client' => ['other-client-id', 'main'];
        yield 'another firewall' => ['test-client-id', null];
    }

    public function testAnExpiredEntryIsIgnored()
    {
        $pool = $this->createPool();
        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), $pool)->refresh($this->createToken());
        $this->clock->sleep(61);
        $httpClient = new MockHttpClient([new JsonMockResponse(['access_token' => 'access-789', 'refresh_token' => 'refresh-789', 'expires_in' => 300])]);
        $token = $this->createToken();

        $this->createSharingRefresher($httpClient, $pool)->refresh($token);

        $this->assertSame(1, $httpClient->getRequestsCount());
        $this->assertSame('access-789', $token->getAttribute('oauth2_access_token'));
    }

    public function testTheResponseIsKeptBeforeTheLockIsReleased()
    {
        $pool = $this->createPool();
        $keptOnRelease = [];
        $store = new RecordingLockStore(null, static function () use ($pool, &$keptOnRelease): void {
            $keptOnRelease[] = \count(array_filter($pool->getValues()));
        });

        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), $pool, new LockFactory($store))->refresh($this->createToken());

        $this->assertCount(2, $store->events);
        $this->assertStringStartsWith('save oidc_token_refresh_lock.', $store->events[0]);
        $this->assertSame('delete '.substr($store->events[0], 5), $store->events[1]);
        $this->assertSame([1], $keptOnRelease);
    }

    public function testTheLockIsReleasedWhenTheProviderFails()
    {
        $pool = $this->createPool();
        $store = new RecordingLockStore();

        try {
            $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['error' => 'invalid_grant'], ['http_code' => 400])]), $pool, new LockFactory($store))->refresh($this->createToken());
            $this->fail(\sprintf('Expected an "%s" to be thrown.', OidcInvalidGrantException::class));
        } catch (OidcInvalidGrantException) {
        }

        $this->assertCount(2, $store->events);
        $this->assertSame('delete '.substr($store->events[0], 5), $store->events[1]);
        $this->assertSame([], array_filter($pool->getValues()));
    }

    public function testNothingIsKeptWhenTheResponseIsRejected()
    {
        $pool = $this->createPool();
        $store = new RecordingLockStore();
        $token = $this->createToken();

        try {
            $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'id_token' => $this->buildIdToken(['sub' => 'user-99'])])]), $pool, new LockFactory($store))->refresh($token);
            $this->fail(\sprintf('Expected an "%s" to be thrown.', AuthenticationException::class));
        } catch (AuthenticationException) {
        }

        $this->assertSame([], array_filter($pool->getValues()));
        $this->assertCount(2, $store->events);
        $this->assertSame('refresh-123', $token->getAttribute('oauth2_refresh_token'));
    }

    public function testALockStoreThatFailsDoesNotPreventTheRenewal()
    {
        $store = $this->createStub(PersistingStoreInterface::class);
        $store->method('save')->willThrowException(new LockStorageException('The lock store is down.'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Could not lock the renewal of the OIDC refresh token, renewing without the lock.');
        $pool = $this->createPool();
        $token = $this->createToken();

        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), $pool, new LockFactory($store), $logger)->refresh($token);

        $this->assertSame('access-456', $token->getAttribute('oauth2_access_token'));
        $this->assertCount(1, array_filter($pool->getValues()));
    }

    /**
     * A lock alone serializes the requests, and the one waiting still replays the refresh token it holds.
     */
    public function testALockFactoryIsNotUsedWithoutAPool()
    {
        $store = new RecordingLockStore();
        $token = $this->createToken();

        $this->createSharingRefresher(new MockHttpClient([new JsonMockResponse(['access_token' => 'access-456', 'refresh_token' => 'refresh-456', 'expires_in' => 300])]), null, new LockFactory($store))->refresh($token);

        $this->assertSame([], $store->events);
        $this->assertSame('access-456', $token->getAttribute('oauth2_access_token'));
    }

    private function createRefresher(MockResponse $tokenEndpointResponse, ?OidcSignatureVerifier $signatureVerifier = null, int $leeway = 30, bool $withClock = true): OidcTokenRefresher
    {
        return new OidcTokenRefresher(
            new OidcClient(new MockHttpClient($tokenEndpointResponse), $this->discovery, 'test-client-id', new ClientSecretPost('test-client-secret')),
            $this->discovery,
            new OidcIdToken($this->clock),
            'test-client-id',
            $signatureVerifier,
            $leeway,
            $withClock ? $this->clock : null,
        );
    }

    private function createSharingRefresher(MockHttpClient $httpClient, ?ArrayAdapter $pool, ?LockFactory $lockFactory = null, ?LoggerInterface $logger = null, string $clientId = 'test-client-id', ?string $firewallName = 'main'): OidcTokenRefresher
    {
        return new OidcTokenRefresher(
            new OidcClient($httpClient, $this->discovery, $clientId, new ClientSecretPost('test-client-secret')),
            $this->discovery,
            new OidcIdToken($this->clock),
            $clientId,
            null,
            30,
            $this->clock,
            $firewallName,
            $lockFactory,
            $pool,
            $logger,
        );
    }

    private function createPool(): ArrayAdapter
    {
        return new ArrayAdapter(0, true, 0, 0, $this->clock);
    }

    /**
     * Encrypts a plaintext the way the refresher keeps a response for "refresh-123", the "main" firewall and the "test-client-id" client.
     */
    private static function encryptEntry(string $plaintext): string
    {
        $iv = random_bytes(12);
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', hash_hkdf('sha256', 'refresh-123', 32, 'Symfony OidcTokenRefresher response key'), \OPENSSL_RAW_DATA, $iv, $tag, pack('Na4a*', 4, 'main', 'test-client-id'), 16);

        return $iv.$tag.$ciphertext;
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function createToken(array $attributes = []): TokenInterface
    {
        $token = new PostAuthenticationToken(new InMemoryUser('user-42', null), 'main', ['ROLE_USER']);
        $token->setAttributes(array_merge([
            'oidc_id_token' => $this->buildIdToken(),
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
            'oauth2_access_token_expires_at' => $this->clock->now()->getTimestamp() - 1,
        ], $attributes));

        return $token;
    }

    /**
     * @param array<string, mixed> $extraClaims
     */
    private function buildIdTokenClaims(array $extraClaims = []): array
    {
        return array_merge([
            'iss' => 'https://provider.example.com',
            'aud' => 'test-client-id',
            'sub' => 'user-42',
            'exp' => $this->clock->now()->getTimestamp() + 3600,
            'iat' => $this->clock->now()->getTimestamp(),
        ], $extraClaims);
    }

    private function buildIdToken(array $extraClaims = []): string
    {
        $encode = static fn (array $value): string => rtrim(strtr(base64_encode(json_encode($value)), '+/', '-_'), '=');

        return $encode(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$encode($this->buildIdTokenClaims($extraClaims)).'.'.rtrim(strtr(base64_encode('fake-signature'), '+/', '-_'), '=');
    }

    private function buildSignedIdToken(array $extraClaims = []): string
    {
        return (new CompactSerializer())->serialize(
            (new JWSBuilder(new AlgorithmManager([new ES256()])))
                ->withPayload(json_encode($this->buildIdTokenClaims($extraClaims)))
                ->addSignature(new JWK([
                    'kty' => 'EC',
                    'crv' => 'P-256',
                    'x' => '0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4',
                    'y' => 'KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo',
                    'd' => 'iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220',
                ]), ['alg' => 'ES256', 'kid' => 'signing-key'])
                ->build()
        );
    }

    private function buildForgedIdToken(array $extraClaims = []): string
    {
        [$header, $payload] = explode('.', $this->buildSignedIdToken($extraClaims));

        return $header.'.'.$payload.'.'.rtrim(strtr(base64_encode('forged-signature'), '+/', '-_'), '=');
    }

    private function createSignatureVerifier(): OidcSignatureVerifier
    {
        return new OidcSignatureVerifier(
            $this->discovery,
            new ArrayAdapter(),
            new MockHttpClient(new JsonMockResponse(['keys' => [[
                'kid' => 'signing-key',
                'kty' => 'EC',
                'crv' => 'P-256',
                'x' => '0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4',
                'y' => 'KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo',
                'use' => 'sig',
                'alg' => 'ES256',
            ]]])),
            ['ES256'],
            clock: $this->clock,
        );
    }
}
