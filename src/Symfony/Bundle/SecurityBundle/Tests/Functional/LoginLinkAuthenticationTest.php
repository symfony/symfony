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

use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandler;
use Symfony\Component\Security\Http\LoginLink\LoginLinkHandlerInterface;

/**
 * @author Ryan Weaver <ryan@symfonycasts.com>
 */
class LoginLinkAuthenticationTest extends AbstractWebTestCase
{
    public function testLoginLinkSuccess()
    {
        if (!class_exists(LoginLinkHandler::class)) {
            $this->markTestSkipped('Login link auth requires symfony/security-http:^5.2');
        }

        $client = $this->createClient(['test_case' => 'LoginLink', 'root_config' => 'config.yml', 'debug' => true]);

        // we need an active request that is under the firewall to use the linker
        $request = Request::create('/get-login-link');
        self::getContainer()->get(RequestStack::class)->push($request);

        /** @var LoginLinkHandlerInterface $loginLinkHandler */
        $loginLinkHandler = self::getContainer()->get(LoginLinkHandlerInterface::class);
        $user = new InMemoryUser('weaverryan', 'foo');
        $loginLink = $loginLinkHandler->createLoginLink($user);
        $this->assertStringContainsString('user=weaverryan', $loginLink);
        $this->assertStringContainsString('hash=', $loginLink);
        $this->assertStringContainsString('expires=', $loginLink);
        $client->request('GET', $loginLink->getUrl());
        $response = $client->getResponse();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['message' => 'Welcome weaverryan!'], json_decode($response->getContent(), true));

        $client->request('GET', $loginLink->getUrl());
        $response = $client->getResponse();
        $this->assertSame(200, $response->getStatusCode());

        $client->request('GET', $loginLink->getUrl());
        $response = $client->getResponse();
        $this->assertSame(302, $response->getStatusCode(), 'Should redirect with an error because max uses are only 2');
    }

    public function testLoginLinkIsNotAcceptedAsRememberMeCookie()
    {
        $client = $this->createClient(['test_case' => 'LoginLink', 'root_config' => 'remember_me.yml']);

        parse_str(parse_url($this->createLoginLink(), \PHP_URL_QUERY), $query);
        $client->getCookieJar()->set(new Cookie('REMEMBERME', ':'.base64_encode($query['user']).':'.$query['expires'].':'.$query['hash']));
        $client->request('GET', '/profile');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }

    public function testRememberMeCookieIsNotAcceptedAsLoginLink()
    {
        $client = $this->createClient(['test_case' => 'LoginLink', 'root_config' => 'remember_me.yml']);

        $client->request('GET', $this->createLoginLink());
        $this->assertNotNull($cookie = $client->getCookieJar()->get('REMEMBERME'));

        [, $user, $expires, $hash] = explode(':', $cookie->getValue(), 4);
        $client->getCookieJar()->clear();
        $client->request('GET', '/login-link-check?'.http_build_query(['user' => base64_decode($user), 'expires' => $expires, 'hash' => $hash]));
        $client->request('GET', '/account');

        $this->assertSame(401, $client->getResponse()->getStatusCode());
    }

    public function testLoginLinkIsNotAcceptedByTheFirewallOfAnotherUserProvider()
    {
        $client = $this->createClient(['test_case' => 'LoginLink', 'root_config' => 'two_user_providers.yml']);

        parse_str(parse_url($this->createLoginLink(), \PHP_URL_QUERY), $query);
        $client->request('GET', '/admin/login-link-check?'.http_build_query($query));
        $client->request('GET', '/admin/account');

        $this->assertSame(401, $client->getResponse()->getStatusCode());

        $client->request('GET', $this->createLoginLink('/admin/get-login-link'));
        $client->request('GET', '/admin/account');

        $this->assertSame(200, $client->getResponse()->getStatusCode());
        $this->assertSame('weaverryan', $client->getResponse()->getContent());
    }

    private function createLoginLink(string $path = '/get-login-link'): string
    {
        $requestStack = self::getContainer()->get(RequestStack::class);
        $requestStack->push(Request::create($path));
        $loginLink = self::getContainer()->get(LoginLinkHandlerInterface::class)->createLoginLink(new InMemoryUser('weaverryan', 'foo'));
        $requestStack->pop();

        return $loginLink->getUrl();
    }
}
