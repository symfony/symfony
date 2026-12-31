<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Functional;

use Jose\Component\Core\JWK;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class OidcLoginRouteLoaderTest extends AbstractWebTestCase
{
    public function testRouteLoaderCanBeImportedWithoutOidcLoginFirewall()
    {
        $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config.yml']);

        $routes = static::getContainer()->get('router')->getRouteCollection();

        $this->assertSame([], array_filter(array_keys($routes->all()), static fn (string $name) => str_starts_with($name, '_oidc_login_')));
        $this->assertNotNull($routes->get('_logout_main'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testLogoutRouteLoaderServiceIsDeprecated()
    {
        $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_legacy_logout_route_loader.yml']);

        $this->expectUserDeprecationMessage('Since symfony/security-bundle 8.2: The "security.route_loader.logout" service is deprecated, use "security.route_loader" instead.');

        $this->assertNotNull(static::getContainer()->get('router')->getRouteCollection()->get('_logout_main'));
    }

    public function testRouteLoaderDeclaresTheCallbackAndStartRoutes()
    {
        $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc.yml']);

        $routes = static::getContainer()->get('router')->getRouteCollection();

        $this->assertSame('/oidc/callback', $routes->get('_oidc_login_callback_oidc')?->getPath());

        $startRoute = $routes->get('_oidc_login_start_oidc');
        $this->assertSame('/oidc/start', $startRoute?->getPath());
        $this->assertSame('security.authenticator.oidc_login.start_controller', $startRoute->getDefault('_controller'));
        $this->assertSame('oidc', $startRoute->getDefault('firewallName'));
    }

    public function testStartRouteRedirectsToTheProvider()
    {
        $discoveryResponse = new MockResponse(json_encode([
            'issuer' => 'https://accounts.example.com',
            'authorization_endpoint' => 'https://accounts.example.com/authorize',
            'token_endpoint' => 'https://accounts.example.com/token',
            'userinfo_endpoint' => 'https://accounts.example.com/userinfo',
            'jwks_uri' => 'https://accounts.example.com/jwks',
        ]), ['response_headers' => ['content-type' => 'application/json']]);

        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc.yml']);
        $client->getContainer()->set('Symfony\Contracts\HttpClient\HttpClientInterface', new MockHttpClient($discoveryResponse));

        $client->request('GET', '/oidc/start');
        $response = $client->getResponse();

        $this->assertSame(302, $response->getStatusCode());

        $location = parse_url($response->headers->get('Location'));
        parse_str($location['query'], $query);

        $this->assertSame('https', $location['scheme']);
        $this->assertSame('accounts.example.com', $location['host']);
        $this->assertSame('/authorize', $location['path']);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('client_id', $query['client_id']);
        $this->assertSame('http://localhost/oidc/callback', $query['redirect_uri']);
        $this->assertSame('openid', $query['scope']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertNotEmpty($query['state']);
        $this->assertNotEmpty($query['nonce']);
        $this->assertNotEmpty($query['code_challenge']);
    }

    public function testTheAuthorizationRequestEventCanTailorTheParams()
    {
        $discoveryResponse = new MockResponse(json_encode([
            'issuer' => 'https://accounts.example.com',
            'authorization_endpoint' => 'https://accounts.example.com/authorize',
            'token_endpoint' => 'https://accounts.example.com/token',
            'userinfo_endpoint' => 'https://accounts.example.com/userinfo',
            'jwks_uri' => 'https://accounts.example.com/jwks',
        ]), ['response_headers' => ['content-type' => 'application/json']]);

        // the config declares two listeners: one on the global dispatcher, which reaches the
        // event through RegisterGlobalSecurityEventListenersPass, and one on the firewall
        // dispatcher the authenticator dispatches on; each sets a parameter of its own
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_event.yml']);
        $client->getContainer()->set('Symfony\Contracts\HttpClient\HttpClientInterface', new MockHttpClient($discoveryResponse));

        $client->request('GET', '/oidc/start');
        $response = $client->getResponse();

        $this->assertSame(302, $response->getStatusCode());

        parse_str(parse_url($response->headers->get('Location'), \PHP_URL_QUERY), $query);

        $this->assertSame('fr-FR', $query['ui_locales']);
        $this->assertSame('login', $query['prompt']);
        $this->assertSame('code', $query['response_type']);
        $this->assertNotEmpty($query['state']);
        $this->assertNotEmpty($query['code_challenge']);
    }

    public function testTheAccessTokenIsRenewedOnTheNextRequest()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_refresh.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
            'oauth2_access_token_expires_at' => time() - 1,
        ]);
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider([
            'access_token' => 'access-456',
            'refresh_token' => 'refresh-456',
            'expires_in' => 300,
        ])));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/start');

        $token = unserialize($client->getRequest()->getSession()->get('_security_oidc'));
        $this->assertSame('access-456', $token->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-456', $token->getAttribute('oauth2_refresh_token'));
        $this->assertGreaterThan(time(), $token->getAttribute('oauth2_access_token_expires_at'));
    }

    /**
     * A lazy firewall, which is what the security recipe configures, asks every listener
     * whether it supports the request before it restores the security token, so a listener
     * that answers on the strength of that token is dropped from the chain for good.
     */
    public function testTheAccessTokenIsRenewedOnALazyFirewall()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_refresh_lazy.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
            'oauth2_access_token_expires_at' => time() - 1,
        ]);
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider([
            'access_token' => 'access-456',
            'refresh_token' => 'refresh-456',
            'expires_in' => 300,
        ])));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/start');

        $token = unserialize($client->getRequest()->getSession()->get('_security_oidc'));
        $this->assertSame('access-456', $token->getAttribute('oauth2_access_token'));
        $this->assertSame('refresh-456', $token->getAttribute('oauth2_refresh_token'));
    }

    public function testTheUserIsLoggedOutWhenTheProviderRejectsTheRefreshToken()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_refresh.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
            'oauth2_access_token_expires_at' => time() - 1,
        ]);
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider(['error' => 'invalid_grant'], 400)));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/start');

        $this->assertNull($client->getRequest()->getSession()->get('_security_oidc'));
    }

    public function testTheUserIsLoggedOutOnALazyFirewallWhenTheProviderRejectsTheRefreshToken()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_refresh_lazy.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
            'oauth2_access_token_expires_at' => time() - 1,
        ]);
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider(['error' => 'invalid_grant'], 400)));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/start');

        $this->assertNull($client->getRequest()->getSession()->get('_security_oidc'));
    }

    public function testTheAccessTokenIsNotRenewedWithoutTheOption()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
            'oauth2_access_token_expires_at' => time() - 1,
        ]);
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider(['access_token' => 'access-456'])));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/start');

        $token = unserialize($client->getRequest()->getSession()->get('_security_oidc'));
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
    }

    public function testTheStartRouteNamesTheDpopKey()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_dpop.yml']);
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider([])));

        $client->request('GET', '/oidc/start');

        parse_str(parse_url($client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $query);
        $this->assertSame(self::dpopKey()->thumbprint('sha256'), $query['dpop_jkt']);
    }

    public function testTheAccessTokenIsRenewedWithADpopProof()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_dpop.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
            'oauth2_access_token_expires_at' => time() - 1,
        ]);
        $proofs = [];
        $provider = $this->mockProvider(['access_token' => 'access-456', 'token_type' => 'DPoP', 'expires_in' => 300]);
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient(static function (string $method, string $url, array $options) use ($provider, &$proofs): MockResponse {
            foreach ($options['headers'] ?? [] as $header) {
                if (str_starts_with($header, 'DPoP: ')) {
                    $proofs[] = substr($header, 6);
                }
            }

            return $provider($method, $url);
        }));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/start');

        $token = unserialize($client->getRequest()->getSession()->get('_security_oidc'));
        $this->assertSame('access-456', $token->getAttribute('oauth2_access_token'));
        $this->assertCount(1, $proofs);
        $header = json_decode(base64_decode(strtr(explode('.', $proofs[0])[0], '-_', '+/')), true);
        $this->assertSame('dpop+jwt', $header['typ']);
        $this->assertSame(self::dpopKey()->toPublic()->all(), $header['jwk']);
    }

    public function testARenewedAccessTokenTheProviderDidNotBindIsRefused()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_dpop.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
            'oauth2_access_token_expires_at' => time() - 1,
        ]);
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider(['access_token' => 'access-456', 'token_type' => 'Bearer', 'expires_in' => 300])));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/start');

        $token = unserialize($client->getRequest()->getSession()->get('_security_oidc'));
        $this->assertSame('access-123', $token->getAttribute('oauth2_access_token'));
    }

    /**
     * RFC 9126, Section 2.1: the request is pushed as authenticated as a token request, and RFC 9449, Section 10.1 adds a proof to it.
     */
    public function testTheAuthorizationRequestIsPushedWithTheClientAuthenticationAndADpopProof()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_par.yml']);
        $pushed = [];
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient(static function (string $method, string $url, array $options) use (&$pushed): MockResponse {
            if (str_contains($url, '/.well-known/openid-configuration')) {
                return new JsonMockResponse([
                    'issuer' => 'https://accounts.example.com',
                    'authorization_endpoint' => 'https://accounts.example.com/authorize',
                    'token_endpoint' => 'https://accounts.example.com/token',
                    'pushed_authorization_request_endpoint' => 'https://accounts.example.com/par',
                    'userinfo_endpoint' => 'https://accounts.example.com/userinfo',
                    'jwks_uri' => 'https://accounts.example.com/jwks',
                ]);
            }

            if ('https://accounts.example.com/par' === $url) {
                $pushed[] = [$method, $options];

                return new JsonMockResponse(['request_uri' => 'urn:example:request', 'expires_in' => 60], ['http_code' => 201]);
            }

            throw new \LogicException(\sprintf('Unexpected request to "%s".', $url));
        }));

        $client->request('GET', '/oidc/start');

        $this->assertSame('https://accounts.example.com/authorize?client_id=client_id&request_uri=urn%3Aexample%3Arequest', $client->getResponse()->headers->get('Location'));
        $this->assertCount(1, $pushed);
        [$method, $options] = $pushed[0];
        $this->assertSame('POST', $method);
        parse_str($options['body'], $body);
        $this->assertSame('client_id', $body['client_id']);
        $this->assertSame('client_secret', $body['client_secret']);
        $this->assertSame('code', $body['response_type']);
        $this->assertSame('http://localhost/oidc/callback', $body['redirect_uri']);
        $this->assertSame(self::dpopKey()->thumbprint('sha256'), $body['dpop_jkt']);
        $proofs = array_values(array_filter($options['headers'], static fn (string $header): bool => str_starts_with($header, 'DPoP: ')));
        $this->assertCount(1, $proofs);
        $proof = json_decode(base64_decode(strtr(explode('.', substr($proofs[0], 6))[1], '-_', '+/')), true);
        $this->assertSame('POST', $proof['htm']);
        $this->assertSame('https://accounts.example.com/par', $proof['htu']);
    }

    private static function dpopKey(): JWK
    {
        return JWK::createFromJson('{"kty":"EC","crv":"P-256","x":"0QEAsI1wGI-dmYatdUZoWSRWggLEpyzopuhwk-YUnA4","y":"KYl-qyZ26HobuYwlQh-r0iHX61thfP82qqEku7i0woo","d":"iA_TV2zvftni_9aFAQwFO_9aypfJFCSpcCyevDvz220"}');
    }

    /**
     * @param array<string, mixed> $tokenEndpointResponse
     */
    private function mockProvider(array $tokenEndpointResponse, int $tokenEndpointStatusCode = 200): \Closure
    {
        return static function (string $method, string $url) use ($tokenEndpointResponse, $tokenEndpointStatusCode): MockResponse {
            if (str_contains($url, '/.well-known/openid-configuration')) {
                return new JsonMockResponse([
                    'issuer' => 'https://accounts.example.com',
                    'authorization_endpoint' => 'https://accounts.example.com/authorize',
                    'token_endpoint' => 'https://accounts.example.com/token',
                    'userinfo_endpoint' => 'https://accounts.example.com/userinfo',
                    'jwks_uri' => 'https://accounts.example.com/jwks',
                ]);
            }

            if (str_contains($url, '/token')) {
                return new JsonMockResponse($tokenEndpointResponse, ['http_code' => $tokenEndpointStatusCode]);
            }

            throw new \LogicException(\sprintf('Unexpected request to "%s".', $url));
        };
    }
}
