<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\OAuth2\ClientAuthentication;

use Jose\Component\Core\JWK;
use Psr\Clock\ClockInterface;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Component\Security\OAuth\ClientAuthentication\AbstractClientAssertion;
use Symfony\Component\Security\OAuth\ClientAuthentication\ClientAuthenticationInterface;
use Symfony\Component\Security\OAuth\ClientAuthentication\PrivateKeyJwt as BasePrivateKeyJwt;

trigger_deprecation('symfony/security-http', '8.3', 'The "%s" class is deprecated, use "%s" instead.', 'Symfony\Component\Security\Http\OAuth2\ClientAuthentication\PrivateKeyJwt', BasePrivateKeyJwt::class);

/**
 * Authenticates the client with an assertion signed by its private key.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 *
 * @deprecated since Symfony 8.3, use Symfony\Component\Security\OAuth\ClientAuthentication\PrivateKeyJwt instead
 */
final class PrivateKeyJwt implements ClientAuthenticationInterface
{
    public const ASSERTION_TYPE = AbstractClientAssertion::ASSERTION_TYPE;
    public const EXPLICIT_TYPE = AbstractClientAssertion::EXPLICIT_TYPE;

    private readonly BasePrivateKeyJwt $clientAuthentication;

    /**
     * @param JWK             $signingKey The private key of the client, whose public half is registered at the provider
     * @param string          $algorithm  The JWA name of the signature algorithm
     * @param int             $lifetime   How long the assertion is valid, in seconds
     * @param ?ClockInterface $clock      The clock the assertion is dated with
     * @param ?OidcDiscovery  $discovery  The discovery of the provider, built with its expected issuer, whose issuer identifier the assertion names as its audience, or null to name the endpoint the request is made to
     */
    public function __construct(
        JWK $signingKey,
        string $algorithm = 'RS256',
        int $lifetime = 60,
        ?ClockInterface $clock = null,
        ?OidcDiscovery $discovery = null,
    ) {
        $this->clientAuthentication = new BasePrivateKeyJwt($signingKey, $algorithm, $lifetime, $clock, $discovery);
    }

    public function authenticate(string $clientId, string $tokenEndpoint, array $options): array
    {
        return $this->clientAuthentication->authenticate($clientId, $tokenEndpoint, $options);
    }

    public function getMethod(): string
    {
        return $this->clientAuthentication->getMethod();
    }
}
