<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Authenticator\Oidc;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Exception\OidcInvalidGrantException;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;

/**
 * Renews the OIDC tokens a security token carries.
 *
 * The renewal goes through the refresh token grant of RFC 6749, Section 6.
 *
 * The tokens the "oidc_login" authenticator obtained are held as attributes of the
 * security token, which the firewall keeps in the session: renewing them in place is
 * what keeps the access token usable to call an API on behalf of the logged-in user,
 * long after the short lifetime the provider gave it.
 *
 * Concurrent requests holding the same refresh token renew it once. When the provider rotates it,
 * the request that renews keeps the response in the pool for a short time, and the others apply it
 * instead of replaying the rotated refresh token (RFC 9700, Section 4.14.2). The lock makes them
 * wait for it. Both must be shared by every instance of the application.
 *
 * The kept response is encrypted with AES-256-GCM, under a key derived with HKDF-SHA-256 from
 * the refresh token it consumed. Only a request holding that refresh token can read it.
 *
 * @see https://datatracker.ietf.org/doc/html/rfc6749#section-6 Refreshing an access token
 * @see https://datatracker.ietf.org/doc/html/rfc9700#section-4.14.2 Refresh token protection
 * @see https://datatracker.ietf.org/doc/html/rfc5869 HKDF
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
final class OidcTokenRefresher
{
    /**
     * How long a response is kept for the concurrent requests, in seconds. It covers them, nothing more.
     */
    private const SHARED_RESPONSE_TTL = 60;

    /**
     * How long the lock lives at most, in seconds, longer than a token request takes.
     */
    private const LOCK_TTL = 30.0;

    /**
     * The HKDF "info" of the key that encrypts a kept response.
     */
    private const KEY_INFO = 'Symfony OidcTokenRefresher response key';

    /**
     * The HKDF "info" of the name of a kept response and of its lock.
     */
    private const NAME_INFO = 'Symfony OidcTokenRefresher response name';

    /**
     * AES-256-GCM (NIST SP 800-38D), as the ANSSI guide to selecting cryptographic algorithms and BSI TR-02102-1 recommend.
     */
    private const CIPHER = 'aes-256-gcm';

    /**
     * A random 96-bit IV, as NIST SP 800-38D, Section 8.2.2 constructs it.
     */
    private const IV_LENGTH = 12;

    private const TAG_LENGTH = 16;

    /**
     * The members of a token endpoint response that are applied to the security token.
     */
    private const RESPONSE_MEMBERS = ['access_token' => true, 'expires_in' => true, 'refresh_token' => true, 'id_token' => true];

    /**
     * @param string                      $clientId          The client the tokens were issued to, checked as the audience of a refreshed ID token
     * @param OidcSignatureVerifier|null  $signatureVerifier Verifies the signature of a refreshed ID token against the
     *                                                       provider JWKS, or null to decode it without verifying it
     * @param int                         $leeway            How many seconds before its expiry the access token is renewed,
     *                                                       so that one handed to a downstream call does not expire in flight
     * @param ClockInterface|null         $clock             The clock the expiry is read and written against, or null to use
     *                                                       the system time
     * @param string|null                 $firewallName      The firewall whose security tokens are renewed, or null to renew
     *                                                       the tokens of any firewall
     * @param LockFactory|null            $lockFactory       Lets one request at a time renew a refresh token, or null to take
     *                                                       no lock; not used without a pool
     * @param CacheItemPoolInterface|null $pool              Keeps a response for the concurrent requests holding the same
     *                                                       refresh token, or null to keep none
     *
     * @throws \LogicException When a pool is given and the "openssl" extension is not loaded
     */
    public function __construct(
        private readonly OidcClientInterface $client,
        private readonly OidcDiscovery $discovery,
        private readonly OidcIdToken $idToken,
        private readonly string $clientId,
        private readonly ?OidcSignatureVerifier $signatureVerifier = null,
        private readonly int $leeway = 30,
        private readonly ?ClockInterface $clock = null,
        private readonly ?string $firewallName = null,
        private readonly ?LockFactory $lockFactory = null,
        private readonly ?CacheItemPoolInterface $pool = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        if (null !== $pool && !\extension_loaded('openssl')) {
            throw new \LogicException('The "openssl" PHP extension is required to keep the OIDC token responses in a cache pool.');
        }
    }

    /**
     * Renews the access token when it is about to expire, and reports whether it did.
     *
     * Nothing happens when the security token carries no refresh token, or when the
     * token endpoint reported no "expires_in", as nothing then says the access token
     * went stale.
     *
     * @throws OidcInvalidGrantException If the provider no longer honors the refresh token
     * @throws AuthenticationException   If the renewal fails for any other reason
     */
    public function refreshIfNeeded(TokenInterface $token): bool
    {
        $refreshToken = $token->hasAttribute('oauth2_refresh_token') ? $token->getAttribute('oauth2_refresh_token') : null;
        $expiresAt = $token->hasAttribute('oauth2_access_token_expires_at') ? $token->getAttribute('oauth2_access_token_expires_at') : null;

        if (!\is_string($refreshToken) || '' === $refreshToken || !is_numeric($expiresAt) || !$this->isTokenOfTheFirewall($token)) {
            return false;
        }

        if (($this->clock?->now()->getTimestamp() ?? time()) + $this->leeway < (int) $expiresAt) {
            return false;
        }

        $this->refresh($token);

        return true;
    }

    /**
     * Renews the access token, whatever its expiry, and stores the new tokens.
     *
     * The security token receives the access token and its expiry, the refresh token when the
     * provider rotated it, and the ID token and its "sid" when it issued a new one.
     *
     * With a pool, a response kept by a concurrent request that consumed the same refresh token
     * is applied instead of calling the provider, validated the same way.
     *
     * @throws OidcInvalidGrantException If the provider no longer honors the refresh token
     * @throws AuthenticationException   If the renewal fails for any other reason
     */
    public function refresh(TokenInterface $token): void
    {
        if (!$this->isTokenOfTheFirewall($token)) {
            throw new AuthenticationException(\sprintf('The security token was created by the "%s" firewall: its refresh token belongs to the provider of that firewall.', method_exists($token, 'getFirewallName') ? $token->getFirewallName() : 'unknown'));
        }

        $refreshToken = $token->hasAttribute('oauth2_refresh_token') ? $token->getAttribute('oauth2_refresh_token') : null;
        if (!\is_string($refreshToken) || '' === $refreshToken) {
            throw new AuthenticationException('The security token carries no OIDC refresh token: the access token cannot be renewed.');
        }

        if (null === $this->pool) {
            $this->renew($token, $refreshToken);

            return;
        }

        $this->renewOnce($token, $refreshToken, $this->pool);
    }

    /**
     * Renews the refresh token once across the concurrent requests that hold it.
     *
     * The request holding the lock renews, then keeps the response before it releases the lock.
     * The next one applies that response. The entry and the lock are named after the refresh token,
     * never in clear.
     *
     * A response that does not rotate the refresh token is not kept: replaying that refresh token
     * is harmless, and a later renewal must reach the provider for a new access token.
     */
    private function renewOnce(TokenInterface $token, #[\SensitiveParameter] string $refreshToken, CacheItemPoolInterface $pool): void
    {
        $name = bin2hex(hash_hkdf('sha256', $refreshToken, 16, self::NAME_INFO));
        $lock = $this->acquireLock('oidc_token_refresh_lock.'.$name);

        try {
            $item = $pool->getItem('oidc_token_refresh.'.$name);
            $key = hash_hkdf('sha256', $refreshToken, 32, self::KEY_INFO);

            if (null !== $response = $this->readResponse($pool, $item, $key)) {
                $this->apply($token, $response['response'], $response['issued_at']);
                $this->logger?->debug('Applied the OIDC token response of a concurrent request.');

                return;
            }

            [$tokenData, $issuedAt] = $this->renew($token, $refreshToken);

            if (!\is_string($tokenData['refresh_token'] ?? null) || '' === $tokenData['refresh_token'] || hash_equals($refreshToken, $tokenData['refresh_token'])) {
                return;
            }

            $pool->save($item->set($this->encrypt(['issued_at' => $issuedAt, 'response' => array_intersect_key($tokenData, self::RESPONSE_MEMBERS)], $key))->expiresAfter(self::SHARED_RESPONSE_TTL));
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Calls the token endpoint and applies its response.
     *
     * @return array{array<string, mixed>, int} The response, and when it was received
     */
    private function renew(TokenInterface $token, #[\SensitiveParameter] string $refreshToken): array
    {
        $tokenData = $this->client->refreshToken($refreshToken);
        $issuedAt = $this->clock?->now()->getTimestamp() ?? time();

        $this->apply($token, $tokenData, $issuedAt);

        return [$tokenData, $issuedAt];
    }

    /**
     * Validates a token endpoint response, then stores its tokens.
     *
     * The whole response is validated before anything is stored, so that a rejected ID token
     * leaves the security token exactly as it was.
     *
     * RFC 6749, Section 6: issuing a new refresh token is a MAY, and the one just used stays
     * valid until the provider replaces it.
     *
     * @param array<string, mixed> $tokenData
     * @param int                  $issuedAt  When the response was received, which "expires_in" counts from
     *
     * @throws AuthenticationException If the response is not valid
     */
    private function apply(TokenInterface $token, #[\SensitiveParameter] array $tokenData, int $issuedAt): void
    {
        if (!\is_string($tokenData['access_token'] ?? null) || '' === $tokenData['access_token']) {
            throw new AuthenticationException('The token endpoint response does not contain a valid "access_token".');
        }

        if (isset($tokenData['id_token'])) {
            $sid = $this->verifyRefreshedIdToken($token, $tokenData['id_token'])['sid'] ?? null;
            $token->setAttribute('oidc_id_token', $tokenData['id_token']);

            if (\is_string($sid) && '' !== $sid) {
                $token->setAttribute('oidc_sid', $sid);
            }
        }

        $token->setAttribute('oauth2_access_token', $tokenData['access_token']);
        $token->setAttribute('oauth2_access_token_expires_at', is_numeric($tokenData['expires_in'] ?? null) ? $issuedAt + (int) $tokenData['expires_in'] : null);

        if (\is_string($tokenData['refresh_token'] ?? null) && '' !== $tokenData['refresh_token']) {
            $token->setAttribute('oauth2_refresh_token', $tokenData['refresh_token']);
        }
    }

    /**
     * Encrypts a response, with the firewall and the client as additional data.
     *
     * @param array{issued_at: int, response: array<string, mixed>} $response
     *
     * @return string The IV, the tag and the ciphertext
     */
    private function encrypt(#[\SensitiveParameter] array $response, #[\SensitiveParameter] string $key): string
    {
        $iv = random_bytes(self::IV_LENGTH);
        $ciphertext = openssl_encrypt(json_encode($response, \JSON_THROW_ON_ERROR), self::CIPHER, $key, \OPENSSL_RAW_DATA, $iv, $tag, $this->additionalData(), self::TAG_LENGTH);

        return $iv.$tag.$ciphertext;
    }

    /**
     * Reads the response a concurrent request kept, or null when there is none it can read.
     *
     * An entry that does not decrypt, such as one written under another refresh token or altered,
     * is deleted and logged.
     *
     * @return array{issued_at: int, response: array<string, mixed>}|null
     */
    private function readResponse(CacheItemPoolInterface $pool, CacheItemInterface $item, #[\SensitiveParameter] string $key): ?array
    {
        if (!$item->isHit()) {
            return null;
        }

        $value = $item->get();
        $plaintext = \is_string($value) && \strlen($value) > self::IV_LENGTH + self::TAG_LENGTH
            ? openssl_decrypt(substr($value, self::IV_LENGTH + self::TAG_LENGTH), self::CIPHER, $key, \OPENSSL_RAW_DATA, substr($value, 0, self::IV_LENGTH), substr($value, self::IV_LENGTH, self::TAG_LENGTH), $this->additionalData())
            : false;
        $response = false !== $plaintext ? json_decode($plaintext, true) : null;

        if (\is_array($response) && \is_int($response['issued_at'] ?? null) && \is_array($response['response'] ?? null)) {
            return ['issued_at' => $response['issued_at'], 'response' => $response['response']];
        }

        $pool->deleteItem($item->getKey());
        $this->logger?->warning('Ignored an unreadable OIDC token response kept by a concurrent request.');

        return null;
    }

    /**
     * The firewall and the client, each length-prefixed.
     */
    private function additionalData(): string
    {
        $firewallName = $this->firewallName ?? '';

        return pack('N', \strlen($firewallName)).$firewallName.$this->clientId;
    }

    /**
     * Waits for the lock, or returns null without one.
     *
     * A lock store that fails does not prevent the renewal.
     */
    private function acquireLock(string $resource): ?LockInterface
    {
        if (null === $this->lockFactory) {
            return null;
        }

        $lock = $this->lockFactory->createLock($resource, self::LOCK_TTL, false);

        try {
            $lock->acquire(true);
        } catch (LockExceptionInterface $e) {
            $this->logger?->warning('Could not lock the renewal of the OIDC refresh token, renewing without the lock.', ['exception' => $e]);

            return null;
        }

        return $lock;
    }

    /**
     * Releases the lock, which expires on its own when the store fails to.
     */
    private function releaseLock(?LockInterface $lock): void
    {
        try {
            $lock?->release();
        } catch (LockExceptionInterface) {
        }
    }

    /**
     * Validates an ID token returned by the refresh token grant.
     *
     * The rules are the ones of OIDC Core 1.0, Section 12.2.
     *
     * Neither a "nonce" nor a "max_age" is checked here: no authorization request was
     * made, and the "auth_time" claim still reports the original authentication.
     *
     * @return array<string, mixed> The claims of the refreshed ID token
     *
     * @throws AuthenticationException If the refreshed ID token does not describe the same authentication
     */
    private function verifyRefreshedIdToken(TokenInterface $token, mixed $idToken): array
    {
        if (!\is_string($idToken) || '' === $idToken) {
            throw new AuthenticationException('The token endpoint response does not contain a valid "id_token".');
        }

        $claims = null !== $this->signatureVerifier ? $this->signatureVerifier->verify($idToken) : $this->idToken->decode($idToken);

        $this->idToken->validateClaims($claims, $this->discovery->getConfiguration()['issuer'] ?? '', $this->clientId);

        $previousIdToken = $token->hasAttribute('oidc_id_token') ? $token->getAttribute('oidc_id_token') : null;
        if (!\is_string($previousIdToken) || '' === $previousIdToken) {
            throw new AuthenticationException('The security token carries no OIDC ID token to compare the refreshed one against.');
        }

        $previousSubject = $this->idToken->decode($previousIdToken)['sub'] ?? null;
        if (!\is_string($previousSubject) || !\is_string($claims['sub'] ?? null) || !hash_equals($previousSubject, $claims['sub'])) {
            throw new AuthenticationException('The "sub" claim of the refreshed ID token does not match the one of the ID token issued at authentication.');
        }

        return $claims;
    }

    /**
     * Firewalls sharing a context share the security token, and the refresh token
     * of one firewall must not be sent to the provider of another one.
     */
    private function isTokenOfTheFirewall(TokenInterface $token): bool
    {
        return null === $this->firewallName || (method_exists($token, 'getFirewallName') && $this->firewallName === $token->getFirewallName());
    }
}
