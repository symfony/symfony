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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\RememberMe\InMemoryTokenProvider;
use Symfony\Component\Security\Core\Authentication\RememberMe\PersistentToken;
use Symfony\Component\Security\Core\Authentication\RememberMe\PersistentTokenInterface;
use Symfony\Component\Security\Core\Authentication\RememberMe\TokenProviderInterface;
use Symfony\Component\Security\Core\Authentication\RememberMe\TokenVerifierInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CookieTheftException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Http\RememberMe\PersistentRememberMeHandler;
use Symfony\Component\Security\Http\RememberMe\RememberMeDetails;
use Symfony\Component\Security\Http\RememberMe\ResponseListener;

class PersistentRememberMeHandlerTest extends TestCase
{
    private $tokenProvider;
    private $userProvider;
    private $requestStack;
    private $request;
    private $handler;
    private $storedToken;

    protected function setUp(): void
    {
        $this->tokenProvider = $this->createMock(TokenProviderInterface::class);
        $this->userProvider = new InMemoryUserProvider();
        $this->userProvider->createUser(new InMemoryUser('wouter', null));
        $this->requestStack = new RequestStack();
        $this->request = Request::create('/login');
        $this->requestStack->push($this->request);
        $this->handler = new PersistentRememberMeHandler($this->tokenProvider, 'secret', $this->userProvider, $this->requestStack, []);
    }

    public function testCreateRememberMeCookie()
    {
        $this->tokenProvider->expects($this->once())
            ->method('createNewToken')
            ->with($this->callback(function ($persistentToken) {
                return $persistentToken instanceof PersistentToken
                    && 'wouter' === $persistentToken->getUserIdentifier()
                    && InMemoryUser::class === $persistentToken->getClass();
            }));

        $this->handler->createRememberMeCookie(new InMemoryUser('wouter', null));
    }

    public function testClearRememberMeCookie()
    {
        $this->tokenProvider->expects($this->once())
            ->method('deleteTokenBySeries')
            ->with('series1');

        $this->request->cookies->set('REMEMBERME', (new RememberMeDetails(InMemoryUser::class, 'wouter', 0, 'series1:tokenvalue'))->toString());

        $this->handler->clearRememberMeCookie();

        $this->assertTrue($this->request->attributes->has(ResponseListener::COOKIE_ATTR_NAME));

        /** @var Cookie $cookie */
        $cookie = $this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $this->assertNull($cookie->getValue());
    }

    public function testClearRememberMeCookieMalformedCookie()
    {
        $this->tokenProvider->expects($this->exactly(0))
            ->method('deleteTokenBySeries');

        $this->request->cookies->set('REMEMBERME', 'malformed');

        $this->handler->clearRememberMeCookie();

        $this->assertTrue($this->request->attributes->has(ResponseListener::COOKIE_ATTR_NAME));

        /** @var Cookie $cookie */
        $cookie = $this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $this->assertNull($cookie->getValue());
    }

    public function testClearRememberMeCookieSentAsAnArray()
    {
        $this->tokenProvider->expects($this->never())
            ->method('deleteTokenBySeries');

        $this->request->cookies->set('REMEMBERME', ['malformed']);

        $this->handler->clearRememberMeCookie();

        $this->assertTrue($this->request->attributes->has(ResponseListener::COOKIE_ATTR_NAME));

        /** @var Cookie $cookie */
        $cookie = $this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $this->assertNull($cookie->getValue());
    }

    public function testConsumeRememberMeCookieValid()
    {
        $this->tokenProvider->expects($this->any())
            ->method('loadTokenBySeries')
            ->with('series1')
            ->willReturn(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', 'tokenvalue', $lastUsed = new \DateTime('-10 min')))
        ;

        $this->tokenProvider->expects($this->once())->method('updateToken')->with('series1');

        $rememberMeDetails = new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:tokenvalue');
        $this->handler->consumeRememberMeCookie($rememberMeDetails);

        // assert that the cookie has been updated with a new base64 encoded token value
        $this->assertTrue($this->request->attributes->has(ResponseListener::COOKIE_ATTR_NAME));

        /** @var Cookie $cookie */
        $cookie = $this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME);
        $rememberParts = explode(':', $rememberMeDetails->toString(), 4);
        $cookieParts = explode(':', $cookie->getValue(), 4);

        $this->assertSame($rememberParts[0], $cookieParts[0]); // class
        $this->assertSame($rememberParts[1], $cookieParts[1]); // identifier
        $this->assertEqualsWithDelta($lastUsed->getTimestamp() + 31536000, (int) $cookieParts[2], 2); // expire
        $this->assertNotSame($rememberParts[3], $cookieParts[3]); // value
        $this->assertSame(explode(':', $rememberParts[3])[0], explode(':', $cookieParts[3])[0]); // series
    }

    public function testConsumeRememberMeCookieInvalidOwner()
    {
        $this->tokenProvider->expects($this->any())
            ->method('loadTokenBySeries')
            ->with('series1')
            ->willReturn(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', 'tokenvalue', new \DateTime('-10 min')))
        ;

        $rememberMeDetails = new RememberMeDetails(InMemoryUser::class, 'jeremy', 360, 'series1:tokenvalue');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie\'s hash is invalid.');
        $this->handler->consumeRememberMeCookie($rememberMeDetails);
    }

    public function testConsumeRememberMeCookieInvalidValue()
    {
        $this->tokenProvider->expects($this->any())
            ->method('loadTokenBySeries')
            ->with('series1')
            ->willReturn(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', 'tokenvalue', new \DateTime('-10 min')))
        ;

        $rememberMeDetails = new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:tokenvalue:somethingelse');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('This token was already used. The account is possibly compromised.');
        $this->handler->consumeRememberMeCookie($rememberMeDetails);
    }

    public function testConsumeRememberMeCookieValidByValidatorWithoutUpdate()
    {
        $verifier = $this->createMock(TokenVerifierInterface::class);
        $handler = new PersistentRememberMeHandler($this->tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, $verifier);

        $persistentToken = new PersistentToken(InMemoryUser::class, 'wouter', 'series1', 'tokenvalue', new \DateTime('30 seconds'));

        $this->tokenProvider->expects($this->any())
            ->method('loadTokenBySeries')
            ->with('series1')
            ->willReturn($persistentToken)
        ;

        $verifier->expects($this->any())
            ->method('verifyToken')
            ->with($persistentToken, 'oldTokenValue')
            ->willReturn(true)
        ;

        $rememberMeDetails = new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:oldTokenValue');
        $handler->consumeRememberMeCookie($rememberMeDetails);

        $this->assertFalse($this->request->attributes->has(ResponseListener::COOKIE_ATTR_NAME));
    }

    public function testConsumeRememberMeCookieInvalidToken()
    {
        $this->expectException(CookieTheftException::class);

        $this->tokenProvider->expects($this->any())
            ->method('loadTokenBySeries')
            ->with('series1')
            ->willReturn(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', 'tokenvalue1', new \DateTime('-10 min')));

        $this->tokenProvider->expects($this->never())->method('updateToken')->with('series1');

        $this->handler->consumeRememberMeCookie(new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:tokenvalue'));
    }

    public function testConsumeRememberMeCookieExpired()
    {
        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie has expired.');

        $this->tokenProvider->expects($this->any())
            ->method('loadTokenBySeries')
            ->with('series1')
            ->willReturn(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', 'tokenvalue', new \DateTime('@'.(time() - (31536000 + 1)))));

        $this->tokenProvider->expects($this->never())->method('updateToken')->with('series1');

        $this->handler->consumeRememberMeCookie(new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:tokenvalue'));
    }

    public function testBase64EncodedTokens()
    {
        $this->tokenProvider->expects($this->any())
            ->method('loadTokenBySeries')
            ->with('series1')
            ->willReturn(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', 'tokenvalue', new \DateTime('-10 min')))
        ;

        $this->tokenProvider->expects($this->once())->method('updateToken')->with('series1');

        $rememberMeDetails = new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:tokenvalue');
        $rememberMeDetails = RememberMeDetails::fromRawCookie(base64_encode($rememberMeDetails->toString()));
        $this->handler->consumeRememberMeCookie($rememberMeDetails);
    }

    public function testConsumeRememberMeCookieOfTheSameRealm()
    {
        $tokenProvider = new InMemoryTokenProvider();
        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, null, 'users');
        $handler->createRememberMeCookie(new InMemoryUser('wouter', null));

        $rememberMeDetails = RememberMeDetails::fromRawCookie($this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME)->getValue());
        [$series] = explode(':', $rememberMeDetails->getValue());

        $this->assertLessThanOrEqual(88, \strlen($tokenProvider->loadTokenBySeries($series)->getTokenValue()));
        $this->assertSame('wouter', $handler->consumeRememberMeCookie($rememberMeDetails)->getUserIdentifier());
    }

    public function testConsumeRememberMeCookieOfAnotherRealm()
    {
        $tokenProvider = new InMemoryTokenProvider();
        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, null, 'users');
        $handler->createRememberMeCookie(new InMemoryUser('wouter', null));

        $rememberMeDetails = RememberMeDetails::fromRawCookie($this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME)->getValue());

        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, null, 'admins');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie\'s hash is invalid.');
        $handler->consumeRememberMeCookie($rememberMeDetails);
    }

    public function testConsumeRememberMeCookieWithThePreviousValueOfATokenOfAnotherRealm()
    {
        $tokenProvider = new InMemoryTokenProvider();
        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, null, 'users');
        $handler->createRememberMeCookie(new InMemoryUser('wouter', null));

        [$series] = explode(':', RememberMeDetails::fromRawCookie($this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME)->getValue())->getValue());

        $verifier = $this->createMock(TokenVerifierInterface::class);
        $verifier->method('verifyToken')->willReturn(true);
        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, $verifier, 'admins');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie\'s hash is invalid.');
        $handler->consumeRememberMeCookie(new RememberMeDetails(InMemoryUser::class, 'wouter', 360, $series.':previousvalue'));
    }

    public function testConsumeRememberMeCookieStoredWithoutRealm()
    {
        $tokenProvider = new InMemoryTokenProvider();
        $tokenProvider->createNewToken(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', 'tokenvalue', new \DateTime('-10 min')));
        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, null, 'users');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie\'s hash is invalid.');
        $handler->consumeRememberMeCookie(new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:tokenvalue'));
    }

    public function testConsumeRememberMeCookieStoredWithRealmByAHandlerWithoutRealm()
    {
        $tokenProvider = new InMemoryTokenProvider();
        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, null, 'users');
        $handler->createRememberMeCookie(new InMemoryUser('wouter', null));

        $rememberMeDetails = RememberMeDetails::fromRawCookie($this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME)->getValue());
        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, []);

        $this->assertSame('wouter', $handler->consumeRememberMeCookie($rememberMeDetails)->getUserIdentifier());
    }

    public function testConsumeRememberMeCookieWithATokenProviderThatStoresATransformedValue()
    {
        $handler = $this->createHandlerWithATokenProviderThatStoresHashes('users');
        $handler->createRememberMeCookie(new InMemoryUser('wouter', null));

        $rememberMeDetails = RememberMeDetails::fromRawCookie($this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME)->getValue());

        $this->assertSame('wouter', $handler->consumeRememberMeCookie($rememberMeDetails)->getUserIdentifier());
    }

    public function testConsumeRememberMeCookieOfAnotherRealmWithATokenProviderThatStoresATransformedValue()
    {
        $handler = $this->createHandlerWithATokenProviderThatStoresHashes('users');
        $handler->createRememberMeCookie(new InMemoryUser('wouter', null));

        $rememberMeDetails = RememberMeDetails::fromRawCookie($this->request->attributes->get(ResponseListener::COOKIE_ATTR_NAME)->getValue());

        $handler = $this->createHandlerWithATokenProviderThatStoresHashes('admins');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie\'s hash is invalid.');
        $handler->consumeRememberMeCookie($rememberMeDetails);
    }

    public function testConsumeRememberMeCookieWithADigestAppendedToAValueThatIsHashedInPart()
    {
        $handler = $this->createHandlerWithATokenProviderThatStoresHashes('admins', 72);
        $tokenValue = base64_encode(random_bytes(64));
        $handler->getTokenProvider()->createNewToken(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', $tokenValue, new \DateTime('-10 min')));

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie\'s hash is invalid.');
        $handler->consumeRememberMeCookie(new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:'.$tokenValue.'.'.$this->hashRealm('admins')));
    }

    public function testConsumeRememberMeCookieWithADigestAppendedToAValueStoredWithoutRealm()
    {
        $tokenProvider = new InMemoryTokenProvider();
        $tokenValue = strtr(base64_encode(random_bytes(33)), '+/', '-_');
        $tokenProvider->createNewToken(new PersistentToken(InMemoryUser::class, 'wouter', 'series1', $tokenValue, new \DateTime('-10 min')));

        $verifier = $this->createStub(TokenVerifierInterface::class);
        $verifier->method('verifyToken')->willReturn(true);
        $handler = new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, $verifier, 'users');

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('The cookie\'s hash is invalid.');
        $handler->consumeRememberMeCookie(new RememberMeDetails(InMemoryUser::class, 'wouter', 360, 'series1:'.$tokenValue.'.'.$this->hashRealm('users')));
    }

    private function createHandlerWithATokenProviderThatStoresHashes(string $realm, int $hashedLength = \PHP_INT_MAX): PersistentRememberMeHandler
    {
        $tokenProvider = $this->createStub(TokenProviderInterface::class);
        $tokenProvider->method('createNewToken')->willReturnCallback(function (PersistentTokenInterface $token) use ($hashedLength) {
            $this->storedToken = new PersistentToken($token->getClass(), $token->getUserIdentifier(), $token->getSeries(), hash('sha256', substr($token->getTokenValue(), 0, $hashedLength)), $token->getLastUsed());
        });
        $tokenProvider->method('loadTokenBySeries')->willReturnCallback(function () {
            return $this->storedToken;
        });

        $verifier = $this->createStub(TokenVerifierInterface::class);
        $verifier->method('verifyToken')->willReturnCallback(static function (PersistentTokenInterface $token, string $tokenValue) use ($hashedLength) {
            return hash_equals($token->getTokenValue(), hash('sha256', substr($tokenValue, 0, $hashedLength)));
        });

        return new PersistentRememberMeHandler($tokenProvider, 'secret', $this->userProvider, $this->requestStack, [], null, $verifier, $realm);
    }

    private function hashRealm(string $realm): string
    {
        return strtr(base64_encode(substr(hash('sha256', 'realm:'.base64_encode($realm), true), 0, 24)), '+/', '-_');
    }
}
