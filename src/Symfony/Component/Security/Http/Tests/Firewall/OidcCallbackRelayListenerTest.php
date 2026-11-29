<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Firewall;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Http\Firewall\OidcCallbackRelayListener;
use Symfony\Component\Security\Http\HttpUtils;

class OidcCallbackRelayListenerTest extends TestCase
{
    public function testSupportsAResponsePostedWithoutTheSessionCookie()
    {
        $this->assertTrue($this->createListener()->supports($this->createCallback()));
    }

    #[DataProvider('provideRequestsLeftToTheAuthenticator')]
    public function testLeavesTheOtherRequestsToTheAuthenticator(Request $request)
    {
        $this->assertFalse($this->createListener()->supports($request));
    }

    public static function provideRequestsLeftToTheAuthenticator(): iterable
    {
        yield 'a response in the query string' => [self::createCallback('GET')];

        $request = self::createCallback();
        $request->cookies->set($request->getSession()->getName(), 'session-id');
        yield 'a response posted with the session cookie' => [$request];

        yield 'a response posted again' => [self::createCallback('POST', '/oidc/callback', ['state' => 'state', '_oidc_relayed' => '1'])];
        yield 'another path' => [self::createCallback('POST', '/login')];
        yield 'no session' => [Request::create('/oidc/callback', 'POST', ['state' => 'state'])];
    }

    #[DataProvider('provideStrictSameSite')]
    public function testDoesNotRelayAStrictSessionCookie(string $sameSite)
    {
        $this->assertFalse($this->createListener($sameSite)->supports($this->createCallback()));
    }

    public static function provideStrictSameSite(): iterable
    {
        yield ['strict'];
        yield ['Strict'];
    }

    #[DataProvider('provideRelayedSameSite')]
    public function testRelaysTheOtherSessionCookies(?string $sameSite)
    {
        $this->assertTrue($this->createListener($sameSite)->supports($this->createCallback()));
    }

    public static function provideRelayedSameSite(): iterable
    {
        yield 'lax' => ['lax'];
        yield 'none' => ['none'];
        yield 'no attribute' => [''];
        yield 'not configured' => [null];
    }

    public function testPostsTheResponseAgainFromTheApplication()
    {
        $request = self::createCallback('POST', '/oidc/callback?_target_path=/admin', [
            'state' => 'the-state',
            'code' => 'the-code',
            'iss' => 'https://provider.example.com',
            'error_description' => '"><script>alert(1)</script>',
            'unrelated' => 'dropped',
            'error' => ['not', 'a', 'string'],
        ]);
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);

        $this->createListener()->authenticate($event);

        $response = $event->getResponse();
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));

        $content = $response->getContent();
        $this->assertStringContainsString('<form method="post" action="/oidc/callback">', $content);
        $this->assertStringContainsString('<input type="hidden" name="state" value="the-state">', $content);
        $this->assertStringContainsString('<input type="hidden" name="code" value="the-code">', $content);
        $this->assertStringContainsString('<input type="hidden" name="iss" value="https://provider.example.com">', $content);
        $this->assertStringContainsString('<input type="hidden" name="error_description" value="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;">', $content);
        $this->assertStringContainsString('<input type="hidden" name="_oidc_relayed" value="1">', $content);
        $this->assertStringNotContainsString('unrelated', $content);
        $this->assertStringNotContainsString('name="error"', $content);
        $this->assertFalse($request->getSession()->isStarted());
    }

    public function testTheContentSecurityPolicyAllowsTheScriptOfThePageOnly()
    {
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), self::createCallback(), HttpKernelInterface::MAIN_REQUEST);

        $this->createListener()->authenticate($event);

        $response = $event->getResponse();
        $this->assertSame(1, preg_match('#<script>(.*?)</script>#', $response->getContent(), $script));
        $this->assertSame(
            \sprintf("default-src 'none'; script-src 'sha256-%s'; frame-ancestors 'none'", base64_encode(hash('sha256', $script[1], true))),
            $response->headers->get('Content-Security-Policy'),
        );
    }

    private function createListener(?string $sessionCookieSameSite = null): OidcCallbackRelayListener
    {
        return new OidcCallbackRelayListener(new HttpUtils(), '/oidc/callback', $sessionCookieSameSite);
    }

    private static function createCallback(string $method = 'POST', string $path = '/oidc/callback', array $parameters = ['state' => 'state', 'code' => 'code']): Request
    {
        $request = Request::create($path, $method, $parameters);
        $request->setSession(new Session(new MockArraySessionStorage()));

        return $request;
    }
}
