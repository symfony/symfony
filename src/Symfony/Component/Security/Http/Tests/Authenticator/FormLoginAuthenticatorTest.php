<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Security\Http\Tests\Authenticator;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\UnsupportedReasons;
use Symfony\Component\Security\Http\Authenticator\FormLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\AuthenticationMethodBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\PasswordUpgradeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Tests\Authenticator\Fixtures\PasswordUpgraderProvider;

class FormLoginAuthenticatorTest extends TestCase
{
    private InMemoryUserProvider $userProvider;
    private AuthenticationSuccessHandlerInterface $successHandler;
    private AuthenticationFailureHandlerInterface $failureHandler;
    private FormLoginAuthenticator $authenticator;

    protected function setUp(): void
    {
        $this->userProvider = new InMemoryUserProvider(['test' => ['password' => 's$cr$t']]);
        $this->successHandler = $this->createStub(AuthenticationSuccessHandlerInterface::class);
        $this->failureHandler = $this->createStub(AuthenticationFailureHandlerInterface::class);
    }

    public function testHandleWhenUsernameEmpty()
    {
        $this->expectException(BadCredentialsException::class);
        $this->expectExceptionMessage('The key "_username" must be a non-empty string.');

        $request = Request::create('/login_check', 'POST', ['_username' => '', '_password' => 's$cr$t']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator();
        $this->authenticator->authenticate($request);
    }

    public function testHandleWhenPasswordEmpty()
    {
        $this->expectException(BadCredentialsException::class);
        $this->expectExceptionMessage('The key "_password" must be a non-empty string.');

        $request = Request::create('/login_check', 'POST', ['_username' => 'foo', '_password' => '']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator();
        $this->authenticator->authenticate($request);
    }

    #[DataProvider('provideUsernamesForLength')]
    public function testHandleWhenUsernameLength($username, $ok)
    {
        if ($ok) {
            $this->expectNotToPerformAssertions();
        } else {
            $this->expectException(BadCredentialsException::class);
            $this->expectExceptionMessage('Username too long.');
        }

        $request = Request::create('/login_check', 'POST', ['_username' => $username, '_password' => 's$cr$t']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator();
        $this->authenticator->authenticate($request);
    }

    public static function provideUsernamesForLength()
    {
        yield [str_repeat('x', UserBadge::MAX_USERNAME_LENGTH + 1), false];
        yield [str_repeat('x', UserBadge::MAX_USERNAME_LENGTH - 1), true];
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringUsernameWithArray($postOnly)
    {
        $request = Request::create('/login_check', 'POST', ['_username' => []]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The key "_username" must be a string, "array" given.');

        $this->authenticator->authenticate($request);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleScalarInPlaceOfTheFormOfANestedUsernameParameter($postOnly)
    {
        $request = Request::create('/login_check', 'POST', ['login' => 'foo']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly, 'username_parameter' => 'login[username]', 'password_parameter' => 'login[password]']);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The key "login[username]" must be a string, "NULL" given.');

        $this->authenticator->authenticate($request);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringUsernameWithInt($postOnly)
    {
        $request = Request::create('/login_check', 'POST', ['_username' => 42]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The key "_username" must be a string, "integer" given.');

        $this->authenticator->authenticate($request);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringUsernameWithObject($postOnly)
    {
        $request = Request::create('/login_check', 'POST', ['_username' => new \stdClass()]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The key "_username" must be a string, "object" given.');

        $this->authenticator->authenticate($request);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringUsernameWithToString($postOnly)
    {
        $usernameObject = $this->createMock(DummyUserClass::class);
        $usernameObject->expects($this->once())->method('__toString')->willReturn('someUsername');

        $request = Request::create('/login_check', 'POST', ['_username' => $usernameObject, '_password' => 's$cr$t']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);
        $this->authenticator->authenticate($request);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringPasswordWithArray(bool $postOnly)
    {
        $request = Request::create('/login_check', 'POST', ['_username' => 'foo', '_password' => []]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The key "_password" must be a string, "array" given.');

        $this->authenticator->authenticate($request);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringPasswordWithToString(bool $postOnly)
    {
        $passwordObject = new class {
            public function __toString(): string
            {
                return 's$cr$t';
            }
        };

        $request = Request::create('/login_check', 'POST', ['_username' => 'foo', '_password' => $passwordObject]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);
        $passport = $this->authenticator->authenticate($request);

        /** @var PasswordCredentials $credentialsBadge */
        $credentialsBadge = $passport->getBadge(PasswordCredentials::class);
        $this->assertSame('s$cr$t', $credentialsBadge->getPassword());
        $this->assertSame([AuthenticationMethod::PASSWORD], $passport->getBadge(AuthenticationMethodBadge::class)->methods);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringCsrfTokenWithArray($postOnly)
    {
        $request = Request::create('/login_check', 'POST', ['_username' => 'foo', '_password' => 'bar', '_csrf_token' => []]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The key "_csrf_token" must be a string, "array" given.');

        $this->authenticator->authenticate($request);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringCsrfTokenWithInt($postOnly)
    {
        $request = Request::create('/login_check', 'POST', ['_username' => 'foo', '_password' => 'bar', '_csrf_token' => 42]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The key "_csrf_token" must be a string, "integer" given.');

        $this->authenticator->authenticate($request);
    }

    #[DataProvider('postOnlyDataProvider')]
    public function testHandleNonStringCsrfTokenWithObject($postOnly)
    {
        $request = Request::create('/login_check', 'POST', ['_username' => 'foo', '_password' => 'bar', '_csrf_token' => new \stdClass()]);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['post_only' => $postOnly]);

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('The key "_csrf_token" must be a string, "object" given.');

        $this->authenticator->authenticate($request);
    }

    public static function postOnlyDataProvider()
    {
        yield [true];
        yield [false];
    }

    public function testCsrfProtection()
    {
        $request = Request::create('/login_check', 'POST', ['_username' => 'wouter', '_password' => 's$cr$t']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->setUpAuthenticator(['enable_csrf' => true]);
        $passport = $this->authenticator->authenticate($request);
        $this->assertTrue($passport->hasBadge(CsrfTokenBadge::class));
    }

    public function testUpgradePassword()
    {
        $request = Request::create('/login_check', 'POST', ['_username' => 'wouter', '_password' => 's$cr$t']);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $this->userProvider = new PasswordUpgraderProvider(['test' => ['password' => 's$cr$t']]);

        $this->setUpAuthenticator();
        $passport = $this->authenticator->authenticate($request);
        $this->assertTrue($passport->hasBadge(PasswordUpgradeBadge::class));
        $badge = $passport->getBadge(PasswordUpgradeBadge::class);
        $this->assertEquals('s$cr$t', $badge->getAndErasePlaintextPassword());
    }

    #[DataProvider('provideContentTypes')]
    public function testSupportsFormOnly(string $contentType, bool $shouldSupport)
    {
        $request = new Request();
        $request->headers->set('CONTENT_TYPE', $contentType);
        $request->server->set('REQUEST_URI', '/login_check');
        $request->setMethod('POST');

        $this->setUpAuthenticator(['form_only' => true]);

        $this->assertSame($shouldSupport, $this->authenticator->supports($request));
    }

    public static function provideContentTypes()
    {
        yield ['application/json', false];
        yield ['application/x-www-form-urlencoded', true];
    }

    #[DataProvider('provideUnsupportedReasons')]
    public function testUnsupportedReasons(array $options, Request $request, array $expectedReasons)
    {
        $request->attributes->set(SecurityRequestAttributes::UNSUPPORTED_REASONS, $reasons = new UnsupportedReasons());
        $this->setUpAuthenticator($options);

        $this->assertSame([] === $expectedReasons, $this->authenticator->supports($request));
        $this->assertSame($expectedReasons, $reasons->all());
    }

    public static function provideUnsupportedReasons(): iterable
    {
        yield 'not a POST' => [[], Request::create('/login_check', 'GET'), ['the request method is "GET", and the "post_only" option requires POST']];
        yield 'other path' => [[], Request::create('/other', 'POST'), ['the request path "/other" does not match the "check_path" option "/login_check"']];
        yield 'not a form' => [['form_only' => true], Request::create('/login_check', 'POST', server: ['CONTENT_TYPE' => 'application/json']), ['the "Content-Type" header is "application/json", and the "form_only" option requires a form one']];

        $request = Request::create('/login_check', 'POST');
        $request->headers->remove('Content-Type');
        yield 'no content type' => [['form_only' => true], $request, ['the "Content-Type" header is missing, and the "form_only" option requires a form one']];

        yield 'post_only disabled' => [['post_only' => false], Request::create('/login_check', 'GET'), []];
        yield 'supported' => [['form_only' => true], Request::create('/login_check', 'POST'), []];
    }

    public function testStartReAuthenticationRedirectsToTheLoginPathWithTheUserFilledIn()
    {
        $request = Request::create('/admin');
        $request->setSession($session = new Session(new MockArraySessionStorage()));
        $request->attributes->set(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE, AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY);

        $this->setUpAuthenticator(['login_path' => '/login', 'use_forward' => false]);
        $response = $this->authenticator->startReAuthentication($request, $this->createToken());

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('http://localhost/login', $response->getTargetUrl());
        $this->assertSame('test', $session->get(SecurityRequestAttributes::LAST_USERNAME));
        $this->assertSame(AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY, $session->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));
    }

    public function testStartReAuthenticationForwardsToTheLoginPath()
    {
        $request = Request::create('/admin');
        $request->setSession($session = new Session(new MockArraySessionStorage()));
        $request->attributes->set(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE, 'IS_AUTHENTICATED_VERY_RECENTLY');

        $httpKernel = $this->createMock(HttpKernelInterface::class);
        $httpKernel->expects($this->once())
            ->method('handle')
            ->with($this->callback(static fn (Request $subRequest) => '/login' === $subRequest->getPathInfo()), HttpKernelInterface::SUB_REQUEST)
            ->willReturn(new Response('the login form'));

        $this->setUpAuthenticator(['login_path' => '/login', 'use_forward' => true]);
        $this->authenticator->setHttpKernel($httpKernel);
        $response = $this->authenticator->startReAuthentication($request, $this->createToken());

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('test', $session->get(SecurityRequestAttributes::LAST_USERNAME));
        $this->assertSame('IS_AUTHENTICATED_VERY_RECENTLY', $session->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));
    }

    public function testStartReAuthenticationWithoutSession()
    {
        $request = Request::create('/admin');
        $request->attributes->set(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE, AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY);

        $this->setUpAuthenticator(['login_path' => '/login', 'use_forward' => false]);
        $response = $this->authenticator->startReAuthentication($request, $this->createToken());

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('http://localhost/login', $response->getTargetUrl());
    }

    public function testAuthenticationSuccessClearsTheReAuthenticationAttribute()
    {
        $request = Request::create('/login_check', 'POST');
        $request->setSession($session = new Session(new MockArraySessionStorage()));
        $session->set(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE, AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY);

        $this->setUpAuthenticator();
        $this->authenticator->onAuthenticationSuccess($request, $this->createToken(), 'main');

        $this->assertFalse($session->has(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));
    }

    private function createToken(): UsernamePasswordToken
    {
        return new UsernamePasswordToken(new InMemoryUser('test', 's$cr$t'), 'main');
    }

    private function setUpAuthenticator(array $options = [])
    {
        $this->authenticator = new FormLoginAuthenticator(new HttpUtils(), $this->userProvider, $this->successHandler, $this->failureHandler, $options);
    }
}

class DummyUserClass
{
    public function __toString(): string
    {
        return '';
    }
}
