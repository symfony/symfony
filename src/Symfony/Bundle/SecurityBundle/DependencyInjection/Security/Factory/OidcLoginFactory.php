<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\DependencyInjection\Security\Factory;

use Jose\Component\Core\Algorithm;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Security\Http\Authenticator\Oidc\OidcClientInterface;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;
use Symfony\Component\Security\Http\Oidc\OidcDiscovery;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * OidcLoginFactory creates services for OpenID Connect Authorization Code Flow authentication.
 *
 * @author Mathieu Santostefano <msantostefano@proton.me>
 *
 * @internal
 */
class OidcLoginFactory extends AbstractFactory implements FirewallListenerFactoryInterface
{
    public const PRIORITY = -25;

    /**
     * @psalm-suppress ParamNameMismatch
     */
    public function addConfiguration(NodeDefinition $node): void
    {
        parent::addConfiguration($node);

        \assert($node instanceof ArrayNodeDefinition);

        $node
            ->validate()
                ->ifTrue(static fn (array $v): bool => null === ($v['client_certificate'] ?? null)
                    && (true === ($v['client_authentication']['tls_client_auth'] ?? null) || true === ($v['client_authentication']['self_signed_tls_client_auth'] ?? null)))
                ->thenInvalid('The OIDC "tls_client_auth" and "self_signed_tls_client_auth" methods require the "client_certificate" option.')
            ->end()
        ;

        $node->children()
            ->scalarNode('provider_uri')
                ->isRequired()
                ->validate()
                    ->ifTrue(static function ($v): bool {
                        // An environment variable is an empty string at this point, so it cannot
                        // be checked here; OidcDiscovery checks the resolved value at runtime.
                        // Declaring the node ->cannotBeEmpty() is what would make the Config
                        // component reject environment variables outright, next to a validator.
                        if ('' === (string) $v) {
                            return false;
                        }

                        return !OidcDiscovery::isSecureUrl((string) $v);
                    })
                    ->thenInvalid('The OIDC "provider_uri" must use HTTPS (got %s): the authorization code, the PKCE verifier and the tokens it is exchanged for are only confidential over TLS. Use HTTPS, or a loopback host (localhost, 127.0.0.1, ::1, *.localhost) for local development.')
                ->end()
                ->info('The OIDC Issuer URL (e.g. "https://accounts.example.com"). Used for .well-known/openid-configuration discovery unless "discovery_uri" is set.')
            ->end()
            ->scalarNode('discovery_uri')
                ->defaultNull()
                ->validate()
                    ->ifTrue(static function ($v): bool {
                        if (null === $v || '' === (string) $v) {
                            return false;
                        }

                        return !preg_match('#^https?://#i', (string) $v) || !OidcDiscovery::isSecureUrl((string) $v);
                    })
                    ->thenInvalid('The OIDC "discovery_uri" must use HTTPS (got %s): a discovery document read over plain HTTP can name any endpoint. Use HTTPS, or a loopback host (localhost, 127.0.0.1, ::1, *.localhost) for local development.')
                ->end()
                ->info('Absolute URL of the discovery document. The "issuer" it announces is still checked against "provider_uri".')
            ->end()
            ->scalarNode('http_client')
                ->resolvesAtCompileTime()
                ->defaultNull()
                ->cannotBeEmpty()
                ->info('The id of the HttpClient service every call to the provider is made with: discovery, JWKS, token and UserInfo endpoints. Defaults to "http_client". A scoped client must scope the discovery host and every host the provider announces.')
            ->end()
            ->scalarNode('client_id')
                ->isRequired()
                ->cannotBeEmpty()
                ->info('The OIDC client identifier.')
            ->end()
            ->append(self::createClientCertificateNode())
            ->arrayNode('client_authentication')
                ->isRequired()
                ->info('How the client authenticates at the token endpoint, which RFC 7591, Section 2 names in its "token_endpoint_auth_method" metadata. Set the method Symfony ships with its parameters, or the id of a service implementing "Symfony\\Component\\Security\\Http\\OAuth2\\ClientAuthentication\\ClientAuthenticationInterface" for a scheme it does not. Exactly one of them.')
                ->example(['client_secret_basic' => '%env(OIDC_CLIENT_SECRET)%'])
                // a bare string is the id of a service, except "none", which is the one
                // method taking no parameter and would otherwise have to be written as a
                // service id or as a single-key mapping to declare a public client
                ->beforeNormalization()
                    ->ifString()
                    ->then(static fn (string $v): array => \in_array($v, ['none', 'tls_client_auth', 'self_signed_tls_client_auth'], true) ? [$v => true] : ['id' => $v])
                ->end()
                // "isRequired" must be set otherwise the following custom validation is not called
                ->validate()
                    ->ifTrue(static fn (array $v): bool => 1 !== \count($v))
                    ->thenInvalid('Exactly one OIDC "client_authentication" method must be configured, got %s. Set "client_secret_basic", "client_secret_post", "client_secret_jwt", "private_key_jwt", "tls_client_auth", "self_signed_tls_client_auth" or "none", or the "id" of your own implementation.')
                ->end()
                ->validate()
                    ->ifTrue(static fn (array $v): bool => false === ($v['none'] ?? null))
                    ->thenInvalid('The OIDC "client_authentication.none" option only takes true, which declares a public client. Set "client_secret_basic" or "client_secret_post" with your client secret to authenticate the client instead.')
                ->end()
                ->validate()
                    ->ifTrue(static fn (array $v): bool => false === ($v['tls_client_auth'] ?? null) || false === ($v['self_signed_tls_client_auth'] ?? null))
                    ->thenInvalid('The OIDC "client_authentication.tls_client_auth" and "client_authentication.self_signed_tls_client_auth" options only take true; the certificate is set with "client_certificate".')
                ->end()
                ->children()
                    ->scalarNode('client_secret_basic')
                        ->cannotBeEmpty()
                        ->info('Send the client secret as HTTP Basic credentials, the "client_secret_basic" method of RFC 6749, Section 2.3.1, which the RFC recommends. Takes the client secret.')
                    ->end()
                    ->scalarNode('client_secret_post')
                        ->cannotBeEmpty()
                        ->info('Send the client secret in the body of the token request, the "client_secret_post" method of RFC 6749, Section 2.3.1. Takes the client secret. Use it for the providers that support nothing else.')
                    ->end()
                    ->booleanNode('none')
                        ->treatNullLike(true)
                        ->info('Declare a public client (a SPA, a mobile or a native application), which holds no secret and relies on PKCE to protect the code exchange. It can disable neither PKCE nor the ID token signature check.')
                    ->end()
                    ->arrayNode('client_secret_jwt')
                        ->info('Authenticate with a JWT assertion keyed with the client secret, the "client_secret_jwt" method of OIDC Core 1.0, Section 9. The secret keys an HMAC and is never sent, but the provider holds it too and could sign an assertion in the name of the client: prefer "private_key_jwt", which nobody but the client can sign. Takes the client secret, or a mapping to also set "algorithm" and "lifetime".')
                        ->example(['secret' => '%env(OIDC_CLIENT_SECRET)%', 'algorithm' => 'HS256'])
                        ->beforeNormalization()
                            ->ifString()
                            ->then(static fn (string $v): array => ['secret' => $v])
                        ->end()
                        ->children()
                            ->scalarNode('secret')
                                ->isRequired()
                                ->cannotBeEmpty()
                                ->info('The client secret, whose octets key the HMAC. It must be at least as long as the digest the algorithm produces, which RFC 7518, Section 3.2 requires and the algorithm itself checks: 32 bytes for "HS256", 48 for "HS384", 64 for "HS512".')
                            ->end()
                            ->enumNode('algorithm')
                                ->values(['HS256', 'HS384', 'HS512'])
                                ->defaultValue('HS256')
                                ->info('The MAC algorithm the assertion is signed with, which must be one your provider announces in "token_endpoint_auth_signing_alg_values_supported".')
                            ->end()
                            ->integerNode('lifetime')
                                ->min(1)
                                ->defaultValue(60)
                                ->info('How long an assertion is valid, in seconds. It is built for one request and sent right away, so keep it short: it is the window a provider that does not track the "jti" would accept a captured assertion in.')
                            ->end()
                            ->enumNode('audience')
                                ->resolvesAtCompileTime()
                                ->values(['issuer', 'token_endpoint'])
                                ->defaultValue('issuer')
                                ->info('The audience of the assertion: the issuer of the provider, or its token endpoint for a provider that refuses the issuer.')
                            ->end()
                        ->end()
                    ->end()
                    ->arrayNode('private_key_jwt')
                        ->info('Authenticate with a JWT assertion signed with the private key of the client, the "private_key_jwt" method of OIDC Core 1.0, Section 9, and the one FAPI 2.0 asks for. The provider only holds the public half, registered as the client "jwks" or fetched from its "jwks_uri", so it learns nothing it could authenticate as the client with.')
                        ->example(['key' => '%env(OIDC_CLIENT_SIGNING_KEY)%', 'algorithm' => 'ES256'])
                        ->beforeNormalization()
                            ->ifString()
                            ->then(static fn (string $v): array => ['key' => $v])
                        ->end()
                        ->children()
                            ->scalarNode('key')
                                ->isRequired()
                                ->cannotBeEmpty()
                                ->info('JSON-encoded JWK of the private key the assertion is signed with. Give it a "kid" when the client publishes several keys, so that the provider knows which one verifies the signature without trying them all.')
                            ->end()
                            ->enumNode('algorithm')
                                ->values(['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES512', 'PS256', 'PS384', 'PS512'])
                                ->defaultValue('RS256')
                                ->info('The signature algorithm the assertion is signed with, which must be one your provider announces in "token_endpoint_auth_signing_alg_values_supported". FAPI 2.0 asks for "PS256" or "ES256".')
                            ->end()
                            ->integerNode('lifetime')
                                ->min(1)
                                ->defaultValue(60)
                                ->info('How long an assertion is valid, in seconds. It is built for one request and sent right away, so keep it short: it is the window a provider that does not track the "jti" would accept a captured assertion in.')
                            ->end()
                            ->enumNode('audience')
                                ->resolvesAtCompileTime()
                                ->values(['issuer', 'token_endpoint'])
                                ->defaultValue('issuer')
                                ->info('The audience of the assertion: the issuer of the provider, or its token endpoint for a provider that refuses the issuer.')
                            ->end()
                        ->end()
                    ->end()
                    ->booleanNode('tls_client_auth')
                        ->treatNullLike(true)
                        ->info('Authenticate with "client_certificate", issued by a certificate authority.')
                    ->end()
                    ->booleanNode('self_signed_tls_client_auth')
                        ->treatNullLike(true)
                        ->info('Authenticate with "client_certificate", self-signed.')
                    ->end()
                    ->scalarNode('id')
                        ->resolvesAtCompileTime()
                        ->cannotBeEmpty()
                        ->info('The id of a service implementing "ClientAuthenticationInterface", for a scheme Symfony does not ship. The method it reports is only known once it is built, so the rules a public client cannot bend are then checked when a login starts on this firewall instead of while the container compiles.')
                    ->end()
                ->end()
            ->end()
            ->arrayNode('dpop')
                ->info('Binds the tokens the provider issues to a key held by this client (DPoP); a token the provider did not bind is refused.')
                ->example(['key' => '%env(OIDC_DPOP_KEY)%', 'algorithm' => 'ES256'])
                ->beforeNormalization()
                    ->ifString()
                    ->then(static fn (string $v): array => ['key' => $v])
                ->end()
                ->children()
                    ->scalarNode('key')
                        ->isRequired()
                        ->cannotBeEmpty()
                        ->info('The private key the proofs are signed with, as a JSON-encoded JWK.')
                    ->end()
                    ->enumNode('algorithm')
                        ->values(['ES256', 'ES384', 'ES512', 'PS256', 'PS384', 'PS512', 'RS256', 'RS384', 'RS512'])
                        ->defaultValue('ES256')
                        ->info('The algorithm the proofs are signed with, among the "dpop_signing_alg_values_supported" of the provider.')
                    ->end()
                ->end()
            ->end()
            ->arrayNode('scope')
                ->beforeNormalization()->castToArray()->end()
                ->scalarPrototype()->end()
                ->defaultValue(['openid'])
                ->info('The scopes of the authorization request, as a list or as a space-separated string. "openid" is always requested, as OIDC requires it; add e.g. "profile" or "email" to get the matching claims from the UserInfo endpoint, and map them onto your own user with a user provider.')
            ->end()
            ->scalarNode('check_path')
                ->resolvesAtCompileTime()
                ->cannotBeEmpty()
                ->defaultValue('/oidc/callback')
                ->info('The firewall path where the OIDC provider redirects after authentication. Must match a redirect URI registered with the provider. A route is declared for this path by the "security.route_loader" service, which the application must import. A route name is accepted too, in which case no route is declared for it.')
            ->end()
            ->scalarNode('start_path')
                ->resolvesAtCompileTime()
                ->cannotBeEmpty()
                ->defaultValue('/oidc/start')
                ->info('The path where the route loader declares a route that starts the flow by redirecting to the provider; link to it e.g. from the login page of a firewall offering several ways to log in. A route name is accepted too, in which case no route is declared for it.')
            ->end()
            ->integerNode('discovery_cache_ttl')
                ->defaultValue(3600)
                ->min(0)
                ->info('TTL in seconds for caching the OIDC discovery configuration, and for the provider JWKS when it advertises no cache lifetime itself.')
            ->end()
            ->integerNode('allowed_time_drift')
                ->defaultValue(0)
                ->min(0)
                ->info('Allowed clock skew in seconds when validating ID token time claims.')
            ->end()
            ->enumNode('user_data_source')
                ->resolvesAtCompileTime()
                ->values(['userinfo', 'id_token'])
                ->defaultValue('userinfo')
                ->info('Where the user claims are read from: "userinfo" (default) fetches them from the UserInfo endpoint; "id_token" reads them from the validated ID token instead, for providers that put the requested claims there, some of which expose no UserInfo endpoint at all, which is then not required to be announced.')
            ->end()
            ->scalarNode('user_identifier_claim')
                ->defaultValue('sub')
                ->info('The claim the user identifier is read from. "sub" (default) is the only claim OIDC guarantees stable and unique for the user. Only pick another claim, e.g. "email", when the provider guarantees its value unique, verified and stable too: whoever controls the value of that claim at the provider owns the matching account here.')
            ->end()
            ->arrayNode('id_token_signature')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('required')
                        ->resolvesAtCompileTime()
                        ->defaultTrue()
                        ->info('When true (default), the ID token signature is verified against the provider JWKS. Setting it to false decodes the ID token without verifying it, which OIDC Core 1.0, Section 3.1.3.7, item 6 only allows because the token comes from the token endpoint over TLS: it is then only as safe as the TLS verification of the HTTP client used for that request, so never turn it off with a client configured with "verify_peer: false" or "verify_host: false", nor behind a TLS-terminating proxy. A public client, whose "client_authentication" reports the "none" method, cannot turn it off at all.')
                    ->end()
                    ->arrayNode('algorithms', 'algorithm')
                        ->beforeNormalization()->castToArray()->end()
                        ->scalarPrototype()->end()
                        ->defaultValue(['RS256'])
                        ->requiresAtLeastOneElement()
                        ->info('The signature algorithms the ID token is accepted to be signed with, among "RS256", "RS384", "RS512", "ES256", "ES384", "ES512", "PS256", "PS384" and "PS512". Defaults to "RS256", the only algorithm OIDC Core 1.0 requires providers to support; list the one your provider announces in "id_token_signing_alg_values_supported" when it signs with another. No HMAC algorithm is accepted, so that a public key can never be used as a shared secret.')
                    ->end()
                    ->booleanNode('enforce_key_usage_verification')
                        ->defaultTrue()
                        ->info('When enabled (default), only keys explicitly designated for signature (via "use":"sig" or a "key_ops" entry containing "sign"/"verify") are accepted. When disabled, keys without any usage designation are also accepted; keys explicitly restricted to encryption are still rejected.')
                    ->end()
                ->end()
            ->end()
            ->arrayNode('pkce')
                ->addDefaultsIfNotSet()
                ->children()
                    ->booleanNode('enabled')
                        ->defaultTrue()
                        ->info('Whether to use PKCE (Proof Key for Code Exchange, RFC 7636), which any current provider should support; only disable it for one that rejects the "code_challenge" parameter. A public client, whose "client_authentication" reports the "none" method, cannot disable it at all.')
                    ->end()
                    ->enumNode('method')
                        ->values(['S256', 'plain'])
                        ->defaultValue('S256')
                        ->info('The PKCE code challenge method. RFC 7636, Section 4.2 mandates "S256" for every client able to compute it, so only ever pick "plain" for a provider that supports nothing else.')
                    ->end()
                ->end()
            ->end()
            ->integerNode('max_age')
                ->min(0)
                ->info('Maximum elapsed seconds since the end-user authentication, sent as the "max_age" authorization parameter; the ID token must then carry an "auth_time" claim, which is checked against this value, "allowed_time_drift" included.')
            ->end()
            ->arrayNode('authorization_params')
                ->normalizeKeys(false)
                ->useAttributeAsKey('name')
                ->scalarPrototype()->end()
                ->defaultValue([])
                ->info('Additional parameters of the authorization request (e.g. "prompt", "display", "ui_locales", "acr_values", "login_hint"). Listen to OidcAuthorizationRequestEvent to compute them per request.')
                ->validate()
                    ->ifTrue(static fn ($v): bool => (bool) array_intersect_key($v, array_flip(['response_type', 'client_id', 'redirect_uri', 'scope', 'state', 'nonce', 'code_challenge', 'code_challenge_method', 'max_age', 'dpop_jkt'])))
                    ->thenInvalid('The OIDC "authorization_params" option cannot set "response_type", "client_id", "redirect_uri", "scope", "state", "nonce", "code_challenge", "code_challenge_method", "max_age" nor "dpop_jkt": the authenticator manages these; use the dedicated "scope", "max_age" and "dpop" options.')
                ->end()
            ->end()
            ->arrayNode('refresh_access_token')
                ->canBeEnabled()
                ->info('Renew the access token with the refresh token grant of RFC 6749, Section 6, so that it stays usable to call an API on behalf of the logged-in user. The provider only issues a refresh token when it was asked for one, e.g. with the "offline_access" scope, and the renewal needs the "expires_in" it is optional for the provider to report. Whether this is enabled or not, the tokens are held as the "oauth2_refresh_token", "oauth2_access_token" and "oauth2_access_token_expires_at" attributes of the security token, and the "security.authenticator.oidc_login.token_refresher.<firewall>" service renews them on demand. Concurrent requests holding the same refresh token renew it once, under "lock_factory", and share the response through "pool".')
                ->children()
                    ->integerNode('leeway')
                        ->defaultValue(30)
                        ->min(0)
                        ->info('How many seconds before its expiry the access token is renewed, so that one handed to a call in flight does not expire on the way.')
                    ->end()
                    ->scalarNode('lock_factory')
                        ->resolvesAtCompileTime()
                        ->defaultValue('auto')
                        ->validate()
                            ->ifTrue(static fn ($v): bool => null !== $v && (!\is_string($v) || '' === $v))
                            ->thenInvalid('The "lock_factory" option of "refresh_access_token" takes "auto", null, or the id of a lock factory, got %s.')
                        ->end()
                        ->info('The id of the lock factory that lets one request at a time renew a refresh token. Every instance of the application must share its store. "auto" takes the one of the Lock component when it is enabled, null takes none.')
                    ->end()
                    ->scalarNode('pool')
                        ->resolvesAtCompileTime()
                        ->defaultValue('cache.security')
                        ->validate()
                            ->ifTrue(static fn ($v): bool => null !== $v && (!\is_string($v) || '' === $v))
                            ->thenInvalid('The "pool" option of "refresh_access_token" takes null or the id of a cache pool, got %s.')
                        ->end()
                        ->info('The id of the cache pool that hands a response rotating the refresh token, encrypted, to the concurrent requests holding the previous one. Every instance of the application must share it. null keeps nothing and takes no lock.')
                    ->end()
                ->end()
            ->end()
            ->booleanNode('enable_end_session')
                ->resolvesAtCompileTime()
                ->defaultFalse()
                ->info('Enable RP-Initiated Logout via the OIDC end_session_endpoint.')
            ->end()
            ->scalarNode('post_logout_redirect_path')
                ->defaultValue('/')
                ->info('Path or route to redirect to after OIDC logout.')
            ->end()
            ->arrayNode('backchannel_logout')
                ->canBeEnabled()
                ->info('Accept the logout tokens the OIDC provider posts when one of its sessions ends.')
                ->children()
                    ->scalarNode('path')
                        ->resolvesAtCompileTime()
                        ->cannotBeEmpty()
                        ->defaultValue('/oidc/backchannel-logout')
                        ->info('Path where the OIDC provider posts its logout tokens.')
                        ->validate()
                            ->ifTrue(static fn (string $v): bool => !str_starts_with($v, '/'))
                            ->thenInvalid('The OIDC "backchannel_logout.path" option must be a path starting with "/".')
                        ->end()
                    ->end()
                    ->scalarNode('cache')
                        ->resolvesAtCompileTime()
                        ->cannotBeEmpty()
                        ->defaultValue('cache.security')
                        ->info('Id of the cache pool remembering the ended provider sessions, shared by every server of the application.')
                    ->end()
                    ->integerNode('lifetime')
                        ->min(1)
                        ->defaultValue(86400)
                        ->info('How long an ended provider session is remembered, in seconds; at least how long a session can stay idle.')
                    ->end()
                ->end()
            ->end()
        ;

        // the two rules a public client cannot bend, checked here for the methods this
        // bundle builds itself, so that a faulty configuration names the firewall it is
        // in and a key that can be grepped for; a "client_authentication.id" only reports
        // its method once built, so the same two rules are checked again by the
        // constructor of OidcLoginAuthenticator, which is what catches that case
        $node
            ->validate()
                ->ifTrue(static fn ($v): bool => $v['backchannel_logout']['enabled'] && !$v['id_token_signature']['required'])
                ->thenInvalid('The OIDC "backchannel_logout" option cannot be enabled while "id_token_signature.required" is false: a logout token arrives from whoever reaches the endpoint, with no token endpoint request and no TLS verification behind it, so its signature is the only thing making it the provider\'s.')
            ->end()
            ->validate()
                ->ifTrue(static fn ($v): bool => isset($v['client_authentication']['none']) && !$v['pkce']['enabled'])
                ->thenInvalid('The OIDC "pkce.enabled" option cannot be false for a public client, declared by "client_authentication.none": a public client sends no secret, so PKCE is the only thing binding the authorization code to it.')
            ->end()
            ->validate()
                ->ifTrue(static fn ($v): bool => isset($v['client_authentication']['none']) && !$v['id_token_signature']['required'])
                ->thenInvalid('The OIDC "id_token_signature.required" option cannot be false for a public client, declared by "client_authentication.none": without the signature check, only the TLS verification of the token request ties the ID token to the provider, which is too little for a public client that has nothing but PKCE protecting its code exchange. Keep the check enabled, or authenticate the client with "client_authentication.client_secret_basic" or "client_authentication.client_secret_post".')
            ->end()
        ;
    }

    /**
     * Builds the node of the certificate the client presents to the provider.
     *
     * It belongs to the client and not to its authentication method, since a client may present one only to have its tokens bound to it (RFC 8705, Section 4).
     */
    private static function createClientCertificateNode(): ArrayNodeDefinition
    {
        $node = new ArrayNodeDefinition('client_certificate');
        $node
            ->info('The TLS client certificate presented to the token and UserInfo endpoints.')
            ->example(['certificate' => '%kernel.project_dir%/config/oidc/client.pem', 'key' => '%kernel.project_dir%/config/oidc/client.key'])
            ->beforeNormalization()
                ->ifString()
                ->then(static fn (string $v): array => ['certificate' => $v])
            ->end()
            ->children()
                ->scalarNode('certificate')
                    ->isRequired()
                    ->cannotBeEmpty()
                    ->info('Path to the PEM file of the certificate.')
                ->end()
                ->scalarNode('key')
                    ->defaultNull()
                    ->cannotBeEmpty()
                    ->info('Path to the PEM file of the private key, when not in the certificate file.')
                ->end()
                ->scalarNode('passphrase')
                    ->defaultNull()
                    ->cannotBeEmpty()
                    ->info('Passphrase of the private key.')
                ->end()
            ->end()
        ;

        return $node;
    }

    /**
     * Registers the client authentication of the firewall and returns its service id.
     *
     * A method this bundle knows is built here, which is what lets the configuration check the
     * rules a public client cannot bend; anything else is the service the "id" option names,
     * whose method is only known once it is built.
     */
    private function createClientAuthentication(ContainerBuilder $container, string $firewallName, array $config, Reference $discovery): string
    {
        if (isset($config['id'])) {
            return $config['id'];
        }

        // the methods with nothing to configure, so every firewall using one shares its service
        foreach (['none', 'tls_client_auth', 'self_signed_tls_client_auth'] as $method) {
            if (isset($config[$method])) {
                return 'security.oauth2.client_authentication.'.$method;
            }
        }

        $method = array_key_first($config);
        $arguments = match ($method) {
            // index 3, the clock, is left to the abstract definition
            'client_secret_jwt' => [$config[$method]['secret'], $config[$method]['algorithm'], $config[$method]['lifetime'], 4 => self::createAssertionAudience($config[$method], $discovery)],
            'private_key_jwt' => [
                (new ChildDefinition('security.oauth2.client_authentication.private_key_jwt.signing_key'))->replaceArgument(0, $config[$method]['key']),
                $config[$method]['algorithm'],
                $config[$method]['lifetime'],
                4 => self::createAssertionAudience($config[$method], $discovery),
            ],
            default => [$config[$method]],
        };

        $clientAuthenticationId = 'security.authenticator.oidc_login.client_authentication.'.$firewallName;
        $definition = $container->setDefinition($clientAuthenticationId, new ChildDefinition('security.oauth2.client_authentication.'.$method));
        foreach ($arguments as $index => $argument) {
            $definition->replaceArgument($index, $argument);
        }

        return $clientAuthenticationId;
    }

    /**
     * What a client assertion names as its audience, or null for the endpoint the request is made to.
     *
     * The issuer is named by the discovery rather than by the configured "provider_uri", and so
     * resolved when the assertion is signed rather than while the container compiles: the two are
     * compared ignoring a trailing slash, and what a provider verifies an audience against is the
     * spelling it announces itself.
     */
    private static function createAssertionAudience(array $config, Reference $discovery): ?Reference
    {
        return 'token_endpoint' === $config['audience'] ? null : $discovery;
    }

    public function getKey(): string
    {
        return 'oidc-login';
    }

    public function getPriority(): int
    {
        return self::PRIORITY;
    }

    public function createAuthenticator(ContainerBuilder $container, string $firewallName, array $config, string $userProviderId): string
    {
        if (!ContainerBuilder::willBeAvailable('symfony/http-client', HttpClientInterface::class, ['symfony/security-bundle'])) {
            throw new LogicException('You cannot use the "oidc-login" authenticator since the HttpClient component is not installed. Try running "composer require symfony/http-client".');
        }

        if (!ContainerBuilder::willBeAvailable('web-token/jwt-library', Algorithm::class, ['symfony/security-bundle'])) {
            throw new LogicException('You cannot use the "oidc-login" authenticator since "web-token/jwt-library" is not installed. Try running "composer require web-token/jwt-library".');
        }

        if (!$container->hasDefinition('security.authenticator.oidc_login')) {
            $loader = new PhpFileLoader($container, new FileLocator(\dirname(__DIR__).'/../../Resources/config'));
            $loader->load('security_authenticator_oidc_login.php');
        }

        // these endpoints must be announced and must not downgrade to plain HTTP the
        // transport of the discovery document; the UserInfo endpoint is only required
        // when it is the source of the user claims, as a provider putting them in the
        // ID token does not necessarily expose one
        $checkedEndpoints = ['authorization_endpoint', 'token_endpoint'];
        if ('userinfo' === $config['user_data_source']) {
            $checkedEndpoints[] = 'userinfo_endpoint';
        }

        // only the aliases this client requests with its certificate: the browser reaches the authorization endpoint
        $checkedMtlsAliases = [];
        if (null !== ($config['client_certificate'] ?? null)) {
            $checkedMtlsAliases = ['token_endpoint'];
            if ('userinfo' === $config['user_data_source']) {
                $checkedMtlsAliases[] = 'userinfo_endpoint';
            }
        }

        $httpClient = new Reference($config['http_client'] ?? 'http_client');

        $discoveryId = 'security.authenticator.oidc_login.discovery.'.$firewallName;
        $discovery = $container
            ->setDefinition($discoveryId, new ChildDefinition('security.authenticator.oidc_login.discovery'))
            ->setLazy(true)
            ->replaceArgument(0, $httpClient)
            // the discovery URL is built from the issuer by OidcDiscovery, which is the only
            // place a "provider_uri" coming from an environment variable can be normalized
            ->replaceArgument(3, $config['provider_uri'])
            ->replaceArgument(4, $config['discovery_cache_ttl'])
            ->replaceArgument(6, $checkedEndpoints)
            ->replaceArgument(7, $checkedMtlsAliases)
            ->addTag('kernel.reset', ['method' => 'reset'])
        ;

        if (null !== $config['discovery_uri']) {
            $discovery->replaceArgument(2, $config['discovery_uri']);
        }

        $idTokenId = 'security.authenticator.oidc_login.id_token.'.$firewallName;
        $container
            ->setDefinition($idTokenId, (new ChildDefinition('security.authenticator.oidc_login.id_token'))
                ->replaceArgument(1, $config['allowed_time_drift'])
            )
        ;

        // sent with each request of OidcClient rather than set on the HTTP client, so that it wins over the options of a scoped client and stays off the discovery and JWKS requests
        $clientCertificate = $config['client_certificate'] ?? null;
        $certificateOptions = [];
        if (null !== $clientCertificate) {
            // null values too, so that the certificate is never paired with a key the HTTP client carries for another one
            $certificateOptions = [
                'local_cert' => $clientCertificate['certificate'],
                'local_pk' => $clientCertificate['key'],
                'passphrase' => $clientCertificate['passphrase'],
            ];
        }

        $dpopProofFactory = null;
        if (isset($config['dpop'])) {
            $dpopProofFactoryId = 'security.authenticator.oidc_login.dpop.'.$firewallName;
            $container
                ->setDefinition($dpopProofFactoryId, new ChildDefinition('security.oauth2.dpop.proof_factory'))
                ->replaceArgument(0, (new ChildDefinition('security.oauth2.dpop.signing_key'))->replaceArgument(0, $config['dpop']['key']))
                ->replaceArgument(1, $config['dpop']['algorithm'])
            ;
            $dpopProofFactory = new Reference($dpopProofFactoryId);
        }

        $oidcClientId = 'security.authenticator.oidc_login.client.'.$firewallName;
        $container
            ->setDefinition($oidcClientId, new ChildDefinition('security.authenticator.oidc_login.client'))
            ->setLazy(true)
            ->replaceArgument(0, $httpClient)
            ->replaceArgument(1, new Reference($discoveryId))
            ->replaceArgument(2, $config['client_id'])
            ->replaceArgument(3, new Reference($this->createClientAuthentication($container, $firewallName, $config['client_authentication'], new Reference($discoveryId))))
            ->replaceArgument(4, $certificateOptions)
            ->replaceArgument(5, $dpopProofFactory)
        ;
        $container->registerAliasForArgument($oidcClientId, OidcClientInterface::class, $firewallName.'.oidc_client', $firewallName);

        $signatureVerifier = null;
        if ($config['id_token_signature']['required']) {
            $signatureVerifierId = 'security.authenticator.oidc_login.signature_verifier.'.$firewallName;
            $container
                ->setDefinition($signatureVerifierId, new ChildDefinition('security.authenticator.oidc_login.signature_verifier'))
                ->setLazy(true)
                ->replaceArgument(0, new Reference($discoveryId))
                ->replaceArgument(2, $httpClient)
                ->replaceArgument(3, $config['id_token_signature']['algorithms'])
                ->replaceArgument(4, $config['discovery_cache_ttl'])
                ->replaceArgument(5, $config['id_token_signature']['enforce_key_usage_verification'])
            ;
            $signatureVerifier = new Reference($signatureVerifierId);
        }

        $refreshPool = $config['refresh_access_token']['pool'];
        $refreshLockFactory = null === $refreshPool ? null : $config['refresh_access_token']['lock_factory'];

        $container
            ->setDefinition('security.authenticator.oidc_login.token_refresher.'.$firewallName, new ChildDefinition('security.authenticator.oidc_login.token_refresher'))
            ->replaceArgument(0, new Reference($oidcClientId))
            ->replaceArgument(1, new Reference($discoveryId))
            ->replaceArgument(2, new Reference($idTokenId))
            ->replaceArgument(3, $config['client_id'])
            ->replaceArgument(4, $signatureVerifier)
            ->replaceArgument(5, $config['refresh_access_token']['leeway'])
            ->replaceArgument(7, $firewallName)
            ->replaceArgument(8, match ($refreshLockFactory) {
                null => null,
                'auto' => new Reference('lock.factory', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                default => new Reference($refreshLockFactory),
            })
            ->replaceArgument(9, null === $refreshPool ? null : new Reference($refreshPool))
        ;

        $authenticatorId = 'security.authenticator.oidc_login.'.$firewallName;
        $options = array_intersect_key($config, $this->options);
        $options['firewall_name'] = $firewallName;
        $options['scope'] = $config['scope'];
        $options['user_data_source'] = $config['user_data_source'];
        $options['user_identifier_claim'] = $config['user_identifier_claim'];
        $options['pkce_enabled'] = $config['pkce']['enabled'];
        $options['pkce_method'] = $config['pkce']['method'];
        if (isset($config['max_age'])) {
            $options['max_age'] = $config['max_age'];
        }

        $container
            ->setDefinition($authenticatorId, new ChildDefinition('security.authenticator.oidc_login'))
            ->replaceArgument(1, new Reference($userProviderId))
            ->replaceArgument(2, new Reference($oidcClientId))
            ->replaceArgument(3, new Reference($discoveryId))
            ->replaceArgument(4, new Reference($idTokenId))
            ->replaceArgument(5, $config['client_id'])
            ->replaceArgument(6, new Reference($this->createAuthenticationSuccessHandler($container, $firewallName, $config)))
            ->replaceArgument(7, new Reference($this->createAuthenticationFailureHandler($container, $firewallName, $config)))
            ->replaceArgument(8, $options)
            ->replaceArgument(9, $config['authorization_params'])
            ->replaceArgument(10, $signatureVerifier)
            ->replaceArgument(12, new Reference('security.event_dispatcher.'.$firewallName))
            ->replaceArgument(13, $dpopProofFactory)
        ;

        if ($config['enable_end_session']) {
            $endSessionListenerId = 'security.authenticator.oidc_login.end_session_listener.'.$firewallName;
            $container
                ->setDefinition($endSessionListenerId, new ChildDefinition('security.authenticator.oidc_login.end_session_listener'))
                ->replaceArgument(0, new Reference($discoveryId))
                ->replaceArgument(2, $config['post_logout_redirect_path'])
                ->replaceArgument(4, $firewallName)
                ->addTag('kernel.event_subscriber', ['dispatcher' => 'security.event_dispatcher.'.$firewallName])
            ;
        }

        if ($config['backchannel_logout']['enabled']) {
            $endedSessionsId = 'security.authenticator.oidc_login.ended_sessions.'.$firewallName;
            $container
                ->setDefinition($endedSessionsId, new ChildDefinition('security.authenticator.oidc_login.ended_sessions'))
                ->replaceArgument(0, new Reference($config['backchannel_logout']['cache']))
                ->replaceArgument(1, $firewallName)
                ->replaceArgument(2, $config['backchannel_logout']['lifetime'])
            ;

            $logoutTokenId = 'security.authenticator.oidc_login.logout_token.'.$firewallName;
            $container
                ->setDefinition($logoutTokenId, new ChildDefinition('security.authenticator.oidc_login.logout_token'))
                ->replaceArgument(1, $config['allowed_time_drift'])
            ;

            $container
                ->setDefinition('security.authenticator.oidc_login.backchannel_logout.'.$firewallName, new ChildDefinition('security.authenticator.oidc_login.backchannel_logout'))
                // never null: the configuration refuses the two options together
                ->replaceArgument(0, $signatureVerifier)
                ->replaceArgument(1, new Reference($logoutTokenId))
                ->replaceArgument(2, new Reference($discoveryId))
                ->replaceArgument(3, $config['client_id'])
                ->replaceArgument(4, new Reference($endedSessionsId))
            ;

            $container
                ->setDefinition('security.authenticator.oidc_login.backchannel_logout_listener.'.$firewallName, new ChildDefinition('security.authenticator.oidc_login.backchannel_logout_listener'))
                ->replaceArgument(0, new Reference($endedSessionsId))
                ->replaceArgument(1, $firewallName)
                // on the global dispatcher, and not on the one of this firewall:
                // RegisterGlobalSecurityEventListenersPass copies a global listener of
                // CheckRefreshedUserEvent onto every firewall dispatcher, which is what has the
                // login refused on a request to any firewall sharing the context it was made in
                ->addTag('kernel.event_listener', ['event' => CheckRefreshedUserEvent::class])
            ;

            $logoutControllerLocator = $container->getDefinition('security.authenticator.oidc_login.backchannel_logout_controller')->getArgument(0);
            $logoutControllerLocator->setValues([$firewallName => new Reference('security.authenticator.oidc_login.backchannel_logout.'.$firewallName)] + $logoutControllerLocator->getValues());

            $logoutPaths = $container->hasParameter('security.oidc_login.backchannel_logout_paths') ? (array) $container->getParameter('security.oidc_login.backchannel_logout_paths') : [];
            $logoutPaths[$firewallName] = $config['backchannel_logout']['path'];
            $container->setParameter('security.oidc_login.backchannel_logout_paths', $logoutPaths);
        }

        $callbackUris = $container->hasParameter('security.oidc_login.callback_uris') ? (array) $container->getParameter('security.oidc_login.callback_uris') : [];
        // a "check_path" holding a route name instead of a path gets no route declared
        // for it; the parameter is always set, as the route loader is wired on it
        if ('/' === $config['check_path'][0]) {
            $callbackUris[$firewallName] = $config['check_path'];
        }
        $container->setParameter('security.oidc_login.callback_uris', $callbackUris);

        $startPaths = $container->hasParameter('security.oidc_login.start_paths') ? (array) $container->getParameter('security.oidc_login.start_paths') : [];
        if ('/' === $config['start_path'][0]) {
            $startPaths[$firewallName] = $config['start_path'];
        }
        $container->setParameter('security.oidc_login.start_paths', $startPaths);

        $startControllerLocator = $container->getDefinition('security.authenticator.oidc_login.start_controller')->getArgument(0);
        $startControllerLocator->setValues([$firewallName => new Reference($authenticatorId)] + $startControllerLocator->getValues());

        return $authenticatorId;
    }

    public function createListeners(ContainerBuilder $container, string $firewallName, array $config): array
    {
        if (!$config['refresh_access_token']['enabled']) {
            return [];
        }

        // the listener runs once the firewall restored the security token from the
        // session, so the renewed tokens are the ones this request and the rest of the
        // session see
        $listenerId = 'security.authenticator.oidc_login.token_refresh_listener.'.$firewallName;
        $container
            ->setDefinition($listenerId, new ChildDefinition('security.authenticator.oidc_login.token_refresh_listener'))
            ->replaceArgument(1, new Reference('security.authenticator.oidc_login.token_refresher.'.$firewallName))
        ;

        return [$listenerId];
    }
}
