<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\AccessToken\Oidc;

use Jose\Component\Checker;
use Jose\Component\Checker\ClaimCheckerManager;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWKSet;
use Jose\Component\Encryption\JWEDecrypter;
use Jose\Component\Encryption\JWETokenSupport;
use Jose\Component\Encryption\Serializer\CompactSerializer as JweCompactSerializer;
use Jose\Component\Encryption\Serializer\JWESerializerManager;
use Jose\Component\Signature\JWS;
use Jose\Component\Signature\JWSTokenSupport;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer as JwsCompactSerializer;
use Jose\Component\Signature\Serializer\JWSSerializerManager;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\AccessToken\Oidc\Exception\InvalidSignatureException;
use Symfony\Component\Security\Http\AccessToken\Oidc\Exception\MissingClaimException;
use Symfony\Component\Security\Http\Authenticator\FallbackUserLoader;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcJwks;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The token handler decodes and validates the token, and retrieves the user identifier from it.
 */
final class OidcTokenHandler implements AccessTokenHandlerInterface, ResetInterface
{
    use OidcTrait;

    /**
     * The "typ" header values RFC 9068 §4 accepts for a JWT access token.
     */
    private const AT_JWT_TYPES = ['at+jwt', 'application/at+jwt'];

    /**
     * The minimum time, in seconds, between two refetches of the keys for tokens naming an unknown "kid".
     */
    private const KEY_ROTATION_COOLDOWN = 60;

    private ?JWKSet $decryptionKeyset = null;
    private ?AlgorithmManager $decryptionAlgorithms = null;
    private bool $enforceEncryption = false;

    private bool $enforceKeyUsageVerification = true;
    private bool $enforceAtJwtType;

    /**
     * @var list<string>
     */
    private array $audiences;

    private ?CacheInterface $discoveryCache = null;
    private ?string $oidcConfigurationCacheKey = null;

    /**
     * @var list<HttpClientInterface>
     */
    private array $discoveryClients = [];

    /**
     * The issuers that the discovery documents fetched through $discoveryClients must announce, or null to accept any allowed one.
     *
     * @var list<string|null>
     */
    private array $discoveryIssuers = [];

    private bool $bindKeysToIssuers = false;

    /**
     * @var OidcDiscovery[]
     */
    private array $discoveries = [];

    /**
     * @param string|list<string> $audience         The identifiers of this resource server, one of which the "aud" of
     *                                              the token must name. A resource server answering for several
     *                                              identifiers, as one deployed behind more than one API base URL is,
     *                                              declares them all.
     * @param list<string>        $issuers          The allowed values of the "iss" claim; when empty, the issuers announced by the discovery documents are allowed
     * @param bool|null           $enforceAtJwtType Whether the "typ" header of the token must be "at+jwt" or "application/at+jwt",
     *                                              which RFC 9068 §4 requires from a JWT access token. This is what tells an access
     *                                              token apart from the ID token the provider issues for the same audience, which
     *                                              would otherwise pass every other check. Turn it off only for providers that do
     *                                              not follow the profile and keep emitting a plain "JWT" type. Defaults to false
     *                                              in 8.2 and to true as of 9.0.
     */
    public function __construct(
        private AlgorithmManager $signatureAlgorithm,
        private ?JWKSet $signatureKeyset,
        string|array $audience,
        private array $issuers,
        private string $claim = 'sub',
        private ?LoggerInterface $logger = null,
        private ?ClockInterface $clock = null,
        private int $allowedTimeDrift = 0,
        ?bool $enforceAtJwtType = null,
    ) {
        $audiences = \is_array($audience) ? array_values($audience) : [$audience];

        if (!$audiences) {
            throw new \InvalidArgumentException(\sprintf('The "$audience" argument of "%s()" cannot be an empty list: a resource server that answers for no identifier can accept no token.', __METHOD__));
        }

        foreach ($audiences as $value) {
            if (!\is_string($value) || '' === $value) {
                throw new \InvalidArgumentException(\sprintf('The "$audience" argument of "%s()" must be a non-empty string or a list of non-empty strings.', __METHOD__));
            }
        }

        $this->audiences = $audiences;

        if (null === $enforceAtJwtType) {
            trigger_deprecation('symfony/security-http', '8.2', 'Not passing a value for the "$enforceAtJwtType" argument of "%s()" is deprecated, pass it explicitly; it will default to true in 9.0.', __METHOD__);
        }

        $this->enforceAtJwtType = $enforceAtJwtType ?? false;
    }

    public function enableJweSupport(JWKSet $decryptionKeyset, AlgorithmManager $decryptionAlgorithms, bool $enforceEncryption): void
    {
        $this->decryptionKeyset = $decryptionKeyset;
        $this->decryptionAlgorithms = $decryptionAlgorithms;
        $this->enforceEncryption = $enforceEncryption;
    }

    /**
     * @param HttpClientInterface|HttpClientInterface[] $client                      A client keyed by a string requires the discovery document it fetches to announce that issuer, a trailing slash aside
     * @param string                                    $oidcConfigurationCacheKey   Base cache key; with several clients or a keyed one, issuer-indexed key sets are cached below its ".issuer_keysets" suffix
     * @param bool                                      $enforceKeyUsageVerification When true (default, strict), only JWKs whose `use` is "sig" or whose
     *                                                                               `key_ops` contains "sign"/"verify" are accepted for signature verification.
     *                                                                               When false (lax), JWKs missing both `use` and `key_ops` are also accepted;
     *                                                                               JWKs explicitly scoped to encryption (`use=enc` or only encryption-related
     *                                                                               `key_ops`) are still rejected. Use the lax mode only with providers known
     *                                                                               to omit `use`/`key_ops` on signing keys.
     */
    public function enableDiscovery(CacheInterface $cache, array|HttpClientInterface $client, string $oidcConfigurationCacheKey, bool $enforceKeyUsageVerification = true): void
    {
        $clients = \is_array($client) ? $client : [$client];
        $this->discoveryCache = $cache;
        $this->discoveryClients = array_values($clients);
        $this->discoveryIssuers = array_map(static fn ($key) => \is_string($key) ? $key : null, array_keys($clients));
        $pinned = array_filter($this->discoveryIssuers, \is_string(...));
        // without allowed issuers, the keys of a discovery document only verify the tokens of the issuer that this document announces
        $this->bindKeysToIssuers = 1 < \count($clients) || $pinned || !$this->issuers;
        $this->oidcConfigurationCacheKey = $this->bindKeysToIssuers ? $oidcConfigurationCacheKey.'.issuer_keysets' : $oidcConfigurationCacheKey;
        $this->enforceKeyUsageVerification = $enforceKeyUsageVerification;

        if ($pinned) {
            // setting or changing an expected issuer must discard the key sets cached without checking it
            $this->oidcConfigurationCacheKey .= '.'.substr(hash('xxh128', serialize($this->discoveryIssuers)), 0, 8);
        }

        // the discovery documents get their own cache entries: $oidcConfigurationCacheKey
        // keeps holding the JWKS, whose lifetime is driven by the JWKS response headers
        $discoveries = [];
        foreach ($this->discoveryClients as $i => $discoveryClient) {
            // the keys are kept aligned with $discoveryClients, which computeDiscoveryKeys() indexes back into
            $discoveries[$i] = new OidcDiscovery($discoveryClient, $cache, cacheKey: $oidcConfigurationCacheKey.'.document.'.$i, checkedEndpoints: ['jwks_uri']);
        }
        $this->discoveries = $discoveries;
    }

    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        if (!class_exists(JWSVerifier::class) || !class_exists(Checker\HeaderCheckerManager::class)) {
            throw new \LogicException('You cannot use the "oidc" token handler since "web-token/jwt-signature" and "web-token/jwt-checker" are not installed. Try running "composer require web-token/jwt-signature web-token/jwt-checker".');
        }

        if (!$this->discoveryClients && !$this->signatureKeyset) {
            throw new \LogicException('You cannot use the "oidc" token handler without JWKSet nor "discovery". Please configure JWKSet in the constructor, or call "enableDiscovery" method.');
        }

        $keys = null;
        if ($this->discoveryClients) {
            $keys = $this->discoveryCache->get($this->oidcConfigurationCacheKey, [$this, 'computeDiscoveryKeys']);
        }

        try {
            $accessToken = $this->decryptIfNeeded($accessToken);
            $jws = (new JWSSerializerManager([new JwsCompactSerializer()]))->unserialize($accessToken);

            $jwkset = $this->signatureKeyset;
            $issuers = $this->issuers;
            if (null !== $keys) {
                if ($this->isSignedWithAnUnknownKey($jws, $keys)) {
                    $keys = $this->refetchDiscoveryKeys($keys);
                }

                $jwkset = $this->bindKeysToIssuers ? $keys : JWKSet::createFromKeyData(['keys' => $keys]);
                $issuers = $issuers ?: array_keys($keys);
            }

            $claims = $this->loadAndVerifyJws($jws, $jwkset);
            $this->verifyClaims($claims, $issuers);

            if (empty($claims[$this->claim])) {
                throw new MissingClaimException(\sprintf('"%s" claim not found.', $this->claim));
            }

            // UserLoader argument can be overridden by a UserProvider on AccessTokenAuthenticator::authenticate
            return new UserBadge($claims[$this->claim], new FallbackUserLoader(function () use ($claims) {
                $claims['user_identifier'] = $claims[$this->claim];

                return $this->createUser($claims);
            }), $claims);
        } catch (\Exception $e) {
            $this->logger?->debug('An error occurred while decoding and validating the token.', [
                'error' => $e->getMessage(),
                'exception' => $e::class,
                'trace' => $e->getTraceAsString(),
            ]);

            throw new BadCredentialsException('Invalid credentials.', $e->getCode(), $e);
        }
    }

    /**
     * Computes the JWKS and sets the cache item TTL from provider headers.
     *
     * With several providers, or when one is expected to announce a given issuer, keys are indexed by the issuer each provider announces, so that a token can only be verified with the keys of its own issuer.
     *
     * The cache entry lifetime is automatically adjusted based on the lowest TTL
     * advertised by the providers (via "Cache-Control: max-age" or "Expires" headers).
     *
     * @return list<array<string, mixed>>|array<string, list<array<string, mixed>>>
     *
     * @internal this method is public to enable async offline cache population
     */
    public function computeDiscoveryKeys(ItemInterface $item): array
    {
        if (!$this->discoveries) {
            throw new \LogicException('No OIDC discovery client configured.');
        }
        $logger = $this->logger;
        try {
            $discoveredKeys = [];
            $minTtl = null;
            $jwkSetResponses = [];

            // the ".well-known" requests are sent first, so that they travel concurrently:
            // the responses are lazy, and only consumed by getConfiguration() below
            foreach ($this->discoveries as $discovery) {
                $discovery->prefetch();
            }

            foreach ($this->discoveries as $i => $discovery) {
                $configuration = $discovery->getConfiguration();
                $issuer = '';

                if ($this->bindKeysToIssuers) {
                    $issuer = $configuration['issuer'] ?? null;
                    $expectedIssuer = $this->discoveryIssuers[$i];

                    if (null !== $expectedIssuer && (!\is_string($issuer) || rtrim($issuer, '/') !== rtrim($expectedIssuer, '/'))) {
                        throw new \RuntimeException(\sprintf('The OIDC provider announced the issuer "%s", which does not match the expected issuer "%s".', \is_string($issuer) ? $issuer : get_debug_type($issuer), $expectedIssuer));
                    }

                    if (!\is_string($issuer) || ($this->issuers ? !\in_array($issuer, $this->issuers, true) : '' === $issuer)) {
                        throw new \RuntimeException(\sprintf('The OIDC provider announced the issuer "%s", which is not allowed.', \is_string($issuer) ? $issuer : get_debug_type($issuer)));
                    }

                    // a provider claiming the issuer of another one would get its keys trusted for that issuer
                    if (isset($jwkSetResponses[$issuer])) {
                        throw new \RuntimeException(\sprintf('The OIDC issuer "%s" is announced by more than one discovery document.', $issuer));
                    }
                }

                // the scheme was checked against the URL that served the document before
                // the configuration was cached, so only the announcement is enforced here
                $jwksUri = self::checkDiscoveredEndpoint($configuration['jwks_uri'] ?? null, 'jwks_uri', null);

                $jwkSetResponses[$issuer] = $this->discoveryClients[$i]->request('GET', $jwksUri, ['max_redirects' => 0]);
            }

            foreach ($jwkSetResponses as $issuer => $response) {
                [$keys, $currentTtl] = OidcJwks::fromResponse($response, $this->enforceKeyUsageVerification, $this->getClock());

                // Default to 1 hour when the provider advertises no TTL
                $currentTtl = $currentTtl ?: 3600;

                // Apply the lowest TTL found to ensure all keys in the set are still valid
                if (null === $minTtl || $currentTtl < $minTtl) {
                    $minTtl = $currentTtl;
                }

                $discoveredKeys[$issuer] = $keys;
            }

            $item->expiresAfter(min($minTtl, OidcJwks::MAX_TTL));

            return $this->bindKeysToIssuers ? $discoveredKeys : $discoveredKeys[''] ?? [];
        } catch (\Exception $e) {
            $logger?->error('An error occurred while requesting OIDC certs.', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            throw new BadCredentialsException('Invalid credentials.', $e->getCode(), $e);
        }
    }

    private function loadAndVerifyJws(JWS $jws, array|JWKSet $jwkset): array
    {
        $jwsVerifier = new JWSVerifier($this->signatureAlgorithm);

        $claims = json_decode($jws->getPayload(), true);
        if (\is_array($jwkset)) {
            $issuer = \is_array($claims) ? ($claims['iss'] ?? null) : null;
            if (!\is_string($issuer) || !\is_array($jwkset[$issuer] ?? null)) {
                throw new InvalidSignatureException();
            }

            $jwkset = JWKSet::createFromKeyData(['keys' => $jwkset[$issuer]]);
        }

        // Verify the signature
        if (method_exists($jwsVerifier, 'verify')) { // web-token/jwt-library >= 4.3
            $verified = $jwsVerifier->verify($jws, $jwkset, 0)->isVerified();
        } else {
            $verified = $jwsVerifier->verifyWithKeySet($jws, $jwkset, 0);
        }
        if (!$verified) {
            throw new InvalidSignatureException();
        }

        $headerCheckers = [new Checker\AlgorithmChecker($this->signatureAlgorithm->list())];
        $mandatoryHeaders = [];
        if ($this->enforceAtJwtType) {
            $headerCheckers[] = new Checker\CallableChecker('typ', static fn ($value) => \is_string($value) && \in_array(strtolower($value), self::AT_JWT_TYPES, true));
            $mandatoryHeaders[] = 'typ';
        }

        $headerCheckerManager = new Checker\HeaderCheckerManager($headerCheckers, [
            new JWSTokenSupport(),
        ]);
        // if this check fails, an InvalidHeaderException is thrown
        $headerCheckerManager->check($jws, 0, $mandatoryHeaders);

        return $claims;
    }

    private function verifyClaims(array $claims, array $issuers): array
    {
        // Verify the claims
        $clock = $this->getClock();
        $checkers = [
            new Checker\IssuedAtChecker(clock: $clock, allowedTimeDrift: $this->allowedTimeDrift),
            new Checker\NotBeforeChecker(clock: $clock, allowedTimeDrift: $this->allowedTimeDrift),
            new Checker\ExpirationTimeChecker(clock: $clock, allowedTimeDrift: $this->allowedTimeDrift),
            new Checker\CallableChecker('aud', fn ($value) => $this->matchesAudience($value)),
            new Checker\IssuerChecker($issuers),
        ];
        $claimCheckerManager = new ClaimCheckerManager($checkers);

        // if this check fails, an InvalidClaimException is thrown
        return $claimCheckerManager->check($claims, ['iat', 'exp', 'aud', 'iss']);
    }

    /**
     * Tells whether an "aud" claim names one of the audiences this resource server answers for.
     *
     * RFC 9068 §2.2 leaves "aud" to RFC 7519, where it is a string or a list of strings, so both
     * shapes are read, and a single match is enough: an access token minted for several resource
     * servers is meant for each of them.
     */
    private function matchesAudience(mixed $audience): bool
    {
        $audiences = array_filter(\is_array($audience) ? $audience : [$audience], \is_string(...));

        return (bool) array_intersect($this->audiences, $audiences);
    }

    private function decryptIfNeeded(string $accessToken): string
    {
        if (null === $this->decryptionKeyset || null === $this->decryptionAlgorithms) {
            $this->logger?->debug('The encrypted tokens (JWE) are not supported. Skipping.');

            return $accessToken;
        }

        $clock = $this->getClock();
        $jweHeaderChecker = new Checker\HeaderCheckerManager(
            [
                new Checker\AlgorithmChecker($this->decryptionAlgorithms->list()),
                new Checker\CallableChecker('enc', fn ($value) => \in_array($value, $this->decryptionAlgorithms->list())),
                new Checker\CallableChecker('cty', static fn ($value) => 'JWT' === $value),
                new Checker\IssuedAtChecker(clock: $clock, allowedTimeDrift: $this->allowedTimeDrift, protectedHeaderOnly: true),
                new Checker\NotBeforeChecker(clock: $clock, allowedTimeDrift: $this->allowedTimeDrift, protectedHeaderOnly: true),
                new Checker\ExpirationTimeChecker(clock: $clock, allowedTimeDrift: $this->allowedTimeDrift, protectedHeaderOnly: true),
            ],
            [new JWETokenSupport()]
        );
        $jweDecrypter = new JWEDecrypter($this->decryptionAlgorithms, null);
        $serializerManager = new JWESerializerManager([new JweCompactSerializer()]);
        try {
            $jwe = $serializerManager->unserialize($accessToken);
            $jweHeaderChecker->check($jwe, 0);
            if (method_exists($jweDecrypter, 'decrypt')) { // web-token/jwt-library >= 4.3
                $result = $jweDecrypter->decrypt($jwe, $this->decryptionKeyset, 0);
                $jwe = $result->getJwe();
                $result = $result->isDecrypted();
            } else {
                $result = $jweDecrypter->decryptUsingKeySet($jwe, $this->decryptionKeyset, 0);
            }
            if (!$result) {
                throw new \RuntimeException('The JWE could not be decrypted.');
            }

            $payload = $jwe->getPayload();
            if (null === $payload) {
                throw new \RuntimeException('The JWE payload is empty.');
            }

            return $payload;
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            if ($this->enforceEncryption) {
                $this->logger?->debug('An error occurred while decrypting the token.', [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
                throw new BadCredentialsException('Encrypted token is required.', 0, $e);
            }
            $this->logger?->debug('The token decryption failed. Skipping as not mandatory.');

            return $accessToken;
        }
    }

    public function reset(): void
    {
        foreach ($this->discoveries as $discovery) {
            $discovery->reset();
        }
    }

    /**
     * Tells whether the token names a signing key that the discovered keys of its issuer do not hold.
     *
     * @param list<array<string, mixed>>|array<string, list<array<string, mixed>>> $keys
     */
    private function isSignedWithAnUnknownKey(JWS $jws, array $keys): bool
    {
        $signature = $jws->getSignature(0);
        $kid = $signature->hasProtectedHeaderParameter('kid') ? $signature->getProtectedHeaderParameter('kid') : null;
        if (!\is_string($kid)) {
            return false;
        }

        if ($this->bindKeysToIssuers) {
            $claims = json_decode($jws->getPayload() ?? '', true);
            $issuer = \is_array($claims) ? ($claims['iss'] ?? null) : null;
            if (!\is_string($issuer) || !\is_array($keys[$issuer] ?? null)) {
                return false;
            }

            $keys = $keys[$issuer];
        }

        foreach ($keys as $key) {
            if ($kid === ($key['kid'] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Fetches the keys again, as a provider that rotated its keys signs with one the cached JWKS does not hold yet.
     *
     * The refetch is throttled, a failed one included, so that tokens naming unknown keys cannot drive one outbound request each.
     *
     * @param list<array<string, mixed>>|array<string, list<array<string, mixed>>> $keys
     *
     * @return list<array<string, mixed>>|array<string, list<array<string, mixed>>>
     */
    private function refetchDiscoveryKeys(array $keys): array
    {
        $allowed = false;
        $this->discoveryCache->get($this->oidcConfigurationCacheKey.'.refetch_cooldown', static function (ItemInterface $item) use (&$allowed): bool {
            $item->expiresAfter(self::KEY_ROTATION_COOLDOWN);

            return $allowed = true;
        });

        if (!$allowed) {
            return $keys;
        }

        try {
            return $this->discoveryCache->get($this->oidcConfigurationCacheKey, [$this, 'computeDiscoveryKeys'], \INF);
        } catch (BadCredentialsException) {
            return $keys;
        }
    }

    private function getClock(): ClockInterface
    {
        return $this->clock ?? new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return \DateTimeImmutable::createFromTimestamp(time());
            }
        };
    }
}
