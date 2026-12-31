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

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class OidcTokenRevocationTest extends AbstractWebTestCase
{
    public function testTheRefreshTokenIsRevokedAtLogout()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_revocation.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => 'refresh-123',
        ]);
        $revocations = [];
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider($revocations)));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/logout');

        $this->assertTrue($client->getResponse()->isRedirect('http://localhost/'));
        $this->assertNull($client->getRequest()->getSession()->get('_security_oidc'));
        $this->assertSame([['POST', 'https://accounts.example.com/revoke', ['client_id' => 'client_id', 'token' => 'refresh-123', 'token_type_hint' => 'refresh_token', 'client_secret' => 'client_secret']]], $revocations);
    }

    public function testTheRevocationLeavesTheEndSessionRedirectAlone()
    {
        $client = $this->createClient(['test_case' => 'OidcLoginRouteLoader', 'root_config' => 'config_oidc_revocation_end_session.yml']);
        $client->loginUser(new InMemoryUser('john', 'test', ['ROLE_USER']), 'oidc', [
            'oidc_id_token' => 'id-token-123',
            'oauth2_access_token' => 'access-123',
            'oauth2_refresh_token' => null,
        ]);
        $revocations = [];
        $client->getContainer()->set(HttpClientInterface::class, new MockHttpClient($this->mockProvider($revocations)));
        $client->getContainer()->get('security.token_storage')->setToken(null);

        $client->request('GET', '/oidc/logout');

        $this->assertStringStartsWith('https://accounts.example.com/logout?id_token_hint=id-token-123', (string) $client->getResponse()->headers->get('Location'));
        $this->assertSame([['POST', 'https://accounts.example.com/revoke', ['client_id' => 'client_id', 'token' => 'access-123', 'token_type_hint' => 'access_token', 'client_secret' => 'client_secret']]], $revocations);
    }

    /**
     * @param list<array{string, string, array<string, mixed>}> $revocations
     */
    private function mockProvider(array &$revocations): \Closure
    {
        return static function (string $method, string $url, array $options) use (&$revocations): MockResponse {
            if (str_contains($url, '/.well-known/openid-configuration')) {
                return new JsonMockResponse([
                    'issuer' => 'https://accounts.example.com',
                    'authorization_endpoint' => 'https://accounts.example.com/authorize',
                    'token_endpoint' => 'https://accounts.example.com/token',
                    'userinfo_endpoint' => 'https://accounts.example.com/userinfo',
                    'jwks_uri' => 'https://accounts.example.com/jwks',
                    'revocation_endpoint' => 'https://accounts.example.com/revoke',
                    'end_session_endpoint' => 'https://accounts.example.com/logout',
                ]);
            }

            if ('https://accounts.example.com/revoke' === $url) {
                parse_str($options['body'], $body);
                $revocations[] = [$method, $url, $body];

                return new MockResponse('', ['http_code' => 200]);
            }

            throw new \LogicException(\sprintf('Unexpected request to "%s".', $url));
        };
    }
}
