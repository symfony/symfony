<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\RememberMe;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Signature\SignatureHasher;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;
use Symfony\Component\Security\Http\RememberMe\SignatureRememberMeHandler;

class SignatureRememberMeHandlerTest extends TestCase
{
    private SignatureHasher $signatureHasher;
    private InMemoryUserProvider $userProvider;
    private Request $request;
    private RequestStack $requestStack;
    private SignatureRememberMeHandler $handler;

    protected function setUp(): void
    {
        $this->signatureHasher = new SignatureHasher(PropertyAccess::createPropertyAccessor(), [], 's3cret');
        $this->userProvider = new InMemoryUserProvider();
        $this->requestStack = new RequestStack();
        $this->request = Request::create('/login');
        $this->requestStack->push($this->request);
        $this->handler = new SignatureRememberMeHandler($this->signatureHasher, $this->userProvider, $this->requestStack, []);
    }

    #[Group('time-sensitive')]
    public function testCreateRememberMeCookie()
    {
        $user = new InMemoryUser('wouter', null);
        $signature = $this->signatureHasher->computeSignatureHash($user, $expire = time() + 31536000);
        $this->userProvider->createUser(new InMemoryUser('wouter', null));

        $this->handler->createRememberMeCookie($user);

        $this->assertTrue($this->request->attributes->has(ResponseListener::COOKIE_ATTR_NAME));

        /** @var Cookie $cookie */
        $cookie = $this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $this->assertEquals(':d291dGVy:'.$expire.':'.$signature, $cookie->getValue());
    }

    public function testClearRememberMeCookie()
    {
        $this->handler->clearRememberMeCookie();

        $this->assertTrue($this->request->attributes->has(ResponseListener::COOKIE_ATTR_NAME));

        /** @var Cookie $cookie */
        $cookie = $this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $this->assertNull($cookie->getValue());
    }

    public function testClearRememberMeCookieKeepsTheCookiesOfOtherHandlers()
    {
        (new SignatureRememberMeHandler($this->signatureHasher, $this->userProvider, $this->requestStack, ['name' => 'OTHER_REMEMBERME']))->clearRememberMeCookie();
        $this->handler->clearRememberMeCookie();

        $response = new Response();
        (new ResponseListener())->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $this->request, HttpKernelInterface::MAIN_REQUEST, $response));

        $cookies = $response->headers->getCookies(ResponseHeaderBag::COOKIES_ARRAY)['']['/'];
        $this->assertSame(['OTHER_REMEMBERME', 'REMEMBERME'], array_keys($cookies));
        $this->assertNull($cookies['OTHER_REMEMBERME']->getValue());
        $this->assertNull($cookies['REMEMBERME']->getValue());
    }

    #[DataProvider('provideCookieNames')]
    public function testThePrefixOfTheCookieNameFollowsTheRequest(string $name, string $url, ?bool $secure, string $expectedName, bool $expectedSecure)
    {
        $requestStack = new RequestStack();
        $requestStack->push($request = Request::create($url));
        $handler = new SignatureRememberMeHandler($this->signatureHasher, $this->userProvider, $requestStack, ['name' => $name, 'secure' => $secure]);

        $handler->createRememberMeCookie(new InMemoryUser('wouter', null));
        $handler->clearRememberMeCookie();

        [$created, $cleared] = $request->attributes->get(ResponseListener::COOKIES_ATTR_NAME);
        $this->assertNotNull($created->getValue());
        $this->assertNull($cleared->getValue());

        foreach ([$created, $cleared] as $cookie) {
            $this->assertSame($expectedName, $cookie->getName());
            $this->assertSame($expectedSecure, $cookie->isSecure());
        }
    }

    public static function provideCookieNames(): iterable
    {
        yield ['__Host-REMEMBERME', 'https://example.com/', null, '__Host-REMEMBERME', true];
        yield ['__Host-REMEMBERME', 'http://example.com/', null, 'REMEMBERME', false];
        yield ['__Host-REMEMBERME', 'http://example.com/', true, '__Host-REMEMBERME', true];
        yield ['__secure-REMEMBERME', 'http://example.com/', null, 'REMEMBERME', false];
        yield ['__Host-Http-REMEMBERME', 'http://example.com/', null, 'REMEMBERME', false];
        yield ['REMEMBERME', 'http://example.com/', null, 'REMEMBERME', false];
    }

    public function testAPrefixedCookieNameIsRejectedWhenTheCookieIsExplicitlyInsecure()
    {
        $handler = new SignatureRememberMeHandler($this->signatureHasher, $this->userProvider, $this->requestStack, ['name' => '__Host-REMEMBERME', 'secure' => false]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The cookie name "__Host-REMEMBERME" uses a reserved prefix, which requires the "secure" flag to be enabled.');

        $handler->clearRememberMeCookie();
    }

    public function testConsumeRememberMeCookieValid()
    {
        $user = new InMemoryUser('wouter', null);
        $signature = $this->signatureHasher->computeSignatureHash($user, $expire = time() + 3600);
        $this->userProvider->createUser(new InMemoryUser('wouter', null));

        $rememberMeDetails = new RememberMeDetails('wouter', $expire, $signature);
        $this->handler->consumeRememberMeCookie($rememberMeDetails);

        $this->assertTrue($this->request->attributes->has(ResponseListener::COOKIE_ATTR_NAME));

        /** @var Cookie $cookie */
        $cookie = $this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $this->assertNotEquals((new RememberMeDetails('wouter', $expire, $signature))->toString(), $cookie->getValue());
    }

    public function testConsumeRememberMeCookieInvalidHash()
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie\'s hash is invalid.');
        $this->handler->consumeRememberMeCookie(new RememberMeDetails('wouter', time() + 600, 'badsignature'));
    }

    public function testConsumeRememberMeCookieExpired()
    {
        $user = new InMemoryUser('wouter', null);
        $signature = $this->signatureHasher->computeSignatureHash($user, 360);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie has expired.');
        $this->handler->consumeRememberMeCookie(new RememberMeDetails('wouter', 360, $signature));
    }

    public function testRememberMeCookieExpiresWithTheClock()
    {
        $clock = new MockClock('2020-01-01 00:00:00 UTC');
        $handler = new SignatureRememberMeHandler(new SignatureHasher(PropertyAccess::createPropertyAccessor(), [], 's3cret', null, null, $clock), $this->userProvider, $this->requestStack, ['lifetime' => 3600], null, $clock);
        $this->userProvider->createUser(new InMemoryUser('wouter', null));

        $handler->createRememberMeCookie(new InMemoryUser('wouter', null));

        /** @var Cookie $cookie */
        $cookie = $this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $this->assertSame(strtotime('2020-01-01 01:00:00 UTC'), $cookie->getExpiresTime());

        $rememberMeDetails = RememberMeDetails::fromRawCookie($cookie->getValue());
        $handler->consumeRememberMeCookie($rememberMeDetails);

        $clock->sleep(3601);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie has expired.');
        $handler->consumeRememberMeCookie($rememberMeDetails);
    }
}
