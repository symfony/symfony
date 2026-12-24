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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecision;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationChecker;
use Symfony\Component\Security\Core\Authorization\ExpressionLanguage;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Authorization\Voter\ClosureVoter;
use Symfony\Component\Security\Core\Authorization\Voter\ExpressionVoter;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\LazyResponseException;
use Symfony\Component\Security\Core\Exception\LogoutException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Attribute\IsGrantedContext;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\EntryPoint\FallbackAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\EntryPoint\ReAuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\EntryPoint\RedirectAuthenticationEntryPoint;
use Symfony\Component\Security\Http\Firewall\ExceptionListener;
use Symfony\Component\Security\Http\HttpUtils;
use Symfony\Component\Security\Http\SecurityRequestAttributes;

class ExceptionListenerTest extends TestCase
{
    #[DataProvider('getAuthenticationExceptionProvider')]
    public function testAuthenticationExceptionWithoutEntryPoint(\Exception $exception, \Exception $eventException)
    {
        $event = $this->createEvent($exception);

        $listener = $this->createExceptionListener();
        $listener->onKernelException($event);

        $this->assertNull($event->getResponse());
        $this->assertEquals($eventException, $event->getThrowable());
    }

    #[DataProvider('getAuthenticationExceptionProvider')]
    public function testAuthenticationExceptionWithEntryPoint(\Exception $exception, \Exception $eventException)
    {
        $event = $this->createEvent($exception);

        $response = new Response('Forbidden', 403);

        $listener = $this->createExceptionListener(null, null, null, $this->createEntryPoint($response));
        $listener->onKernelException($event);

        $this->assertTrue($event->isAllowingCustomResponseCode());

        $this->assertEquals('Forbidden', $event->getResponse()->getContent());
        $this->assertEquals(403, $event->getResponse()->getStatusCode());
        $this->assertSame($exception, $event->getThrowable());
    }

    public static function getAuthenticationExceptionProvider()
    {
        return [
            [$e = new AuthenticationException(), new HttpException(Response::HTTP_UNAUTHORIZED, '', $e, [], 0)],
            [new \LogicException('random', 0, $e = new AuthenticationException()), new HttpException(Response::HTTP_UNAUTHORIZED, '', $e, [], 0)],
            [new \LogicException('random', 0, $e = new AuthenticationException('embed', 0, new AuthenticationException())), new HttpException(Response::HTTP_UNAUTHORIZED, 'embed', $e, [], 0)],
            [new \LogicException('random', 0, $e = new AuthenticationException('embed', 0, new AccessDeniedException())), new HttpException(Response::HTTP_UNAUTHORIZED, 'embed', $e, [], 0)],
            [$e = new AuthenticationException('random', 0, new \LogicException()), new HttpException(Response::HTTP_UNAUTHORIZED, 'random', $e, [], 0)],
        ];
    }

    #[DataProvider('getAccessDeniedExceptionProvider')]
    public function testAccessDeniedExceptionFullFledgedAndWithoutAccessDeniedHandlerAndWithoutErrorPage(\Exception $exception, ?\Exception $eventException = null)
    {
        $event = $this->createEvent($exception);

        $listener = $this->createExceptionListener(null, $this->createTrustResolver(true));
        $listener->onKernelException($event);

        $this->assertNull($event->getResponse());
        $this->assertSame($eventException ?? $exception, $event->getThrowable()->getPrevious());
    }

    #[DataProvider('getAccessDeniedExceptionProvider')]
    public function testAccessDeniedExceptionFullFledgedAndWithoutAccessDeniedHandlerAndWithErrorPage(\Exception $exception, ?\Exception $eventException = null)
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturn(new Response('Unauthorized', 401));

        $event = $this->createEvent($exception, $kernel);

        $httpUtils = $this->createMock(HttpUtils::class);
        $httpUtils->expects($this->once())->method('createRequest')->willReturn(Request::create('/error'));

        $listener = $this->createExceptionListener(null, $this->createTrustResolver(true), $httpUtils, null, '/error');
        $listener->onKernelException($event);

        $this->assertTrue($event->isAllowingCustomResponseCode());

        $this->assertEquals('Unauthorized', $event->getResponse()->getContent());
        $this->assertEquals(401, $event->getResponse()->getStatusCode());
        $this->assertSame($eventException ?? $exception, $event->getThrowable()->getPrevious());
    }

    #[DataProvider('getAccessDeniedExceptionProvider')]
    public function testAccessDeniedExceptionFullFledgedAndWithAccessDeniedHandlerAndWithoutErrorPage(\Exception $exception, ?\Exception $eventException = null)
    {
        $event = $this->createEvent($exception);

        $accessDeniedHandler = $this->createMock(AccessDeniedHandlerInterface::class);
        $accessDeniedHandler->expects($this->once())->method('handle')->willReturn(new Response('error'));

        $listener = $this->createExceptionListener(null, $this->createTrustResolver(true), null, null, null, $accessDeniedHandler);
        $listener->onKernelException($event);

        $this->assertEquals('error', $event->getResponse()->getContent());
        $this->assertSame($eventException ?? $exception, $event->getThrowable()->getPrevious());
    }

    #[DataProvider('getAccessDeniedExceptionProvider')]
    public function testAccessDeniedExceptionNotFullFledged(\Exception $exception, ?\Exception $eventException = null)
    {
        $event = $this->createEvent($exception);

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects($this->once())->method('getToken')->willReturn(new NullToken());

        $listener = $this->createExceptionListener($tokenStorage, $this->createTrustResolver(false), null, $this->createEntryPoint());
        $listener->onKernelException($event);

        $this->assertEquals('OK', $event->getResponse()->getContent());
        $this->assertSame($eventException ?? $exception, $event->getThrowable()->getPrevious());
    }

    #[DataProvider('getTargetPathProvider')]
    public function testTargetPathIsNotSavedForSubresources(array $headers, ?string $targetPath)
    {
        $request = Request::create('/protected');
        $request->headers->add($headers);
        $request->setSession($session = new Session(new MockArraySessionStorage()));
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new AuthenticationException());

        $listener = $this->createExceptionListener(null, null, null, $this->createEntryPoint());
        $listener->onKernelException($event);

        $this->assertSame($targetPath, $session->get('_security.key.target_path'));
    }

    public static function getTargetPathProvider(): iterable
    {
        yield 'no fetch metadata' => [[], 'http://localhost/protected'];
        yield 'navigation' => [['Sec-Fetch-Mode' => 'navigate'], 'http://localhost/protected'];
        yield 'fetch(), as used by Turbo' => [['Sec-Fetch-Mode' => 'cors'], 'http://localhost/protected'];
        yield 'image' => [['Sec-Fetch-Mode' => 'no-cors', 'Sec-Fetch-Dest' => 'image'], null];
        yield 'script' => [['Sec-Fetch-Mode' => 'no-cors', 'Sec-Fetch-Dest' => 'script'], null];
        yield 'XMLHttpRequest' => [['X-Requested-With' => 'XMLHttpRequest'], null];
    }

    public function testLogoutException()
    {
        $event = $this->createEvent(new LogoutException('Invalid CSRF.'));

        $listener = $this->createExceptionListener();
        $listener->onKernelException($event);

        $this->assertEquals('Invalid CSRF.', $event->getThrowable()->getMessage());
        $this->assertEquals(403, $event->getThrowable()->getStatusCode());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testRegisterIsDeprecated()
    {
        $listener = $this->createExceptionListener();
        $dispatcher = new EventDispatcher();

        $this->expectUserDeprecationMessage('Since symfony/security-http 8.2: The "Symfony\\Component\\Security\\Http\\Firewall\\ExceptionListener::register()" method is deprecated and will be removed in 9.0, register "onKernelException()" on the "kernel.exception" event instead.');

        $listener->register($dispatcher);

        $this->assertNotEmpty($dispatcher->getListeners());
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testUnregisterIsDeprecated()
    {
        $listener = $this->createExceptionListener();
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(KernelEvents::EXCEPTION, $listener->onKernelException(...), 1);

        $this->expectUserDeprecationMessage('Since symfony/security-http 8.2: The "Symfony\\Component\\Security\\Http\\Firewall\\ExceptionListener::unregister()" method is deprecated and will be removed in 9.0, register "onKernelException()" on the "kernel.exception" event instead.');

        $listener->unregister($dispatcher);

        $this->assertSame([], $dispatcher->getListeners());
    }

    public function testResponseOfTheEntryPointIsPrivate()
    {
        $response = (new Response('Login'))->setPublic();

        $event = $this->createEvent(new AuthenticationException());
        $this->createExceptionListener(null, null, null, $this->createEntryPoint($response))->onKernelException($event);

        $this->assertSame($response, $event->getResponse());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testResponseOfTheAccessDeniedHandlerIsPrivate()
    {
        $response = (new Response('Denied'))->setPublic();
        $accessDeniedHandler = $this->createMock(AccessDeniedHandlerInterface::class);
        $accessDeniedHandler->expects($this->once())->method('handle')->willReturn($response);

        $event = $this->createEvent(new AccessDeniedException());
        $this->createExceptionListener(null, $this->createTrustResolver(true), null, null, null, $accessDeniedHandler)->onKernelException($event);

        $this->assertSame($response, $event->getResponse());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testResponseOfTheErrorPageIsPrivate()
    {
        $response = (new Response('Denied'))->setPublic();
        $kernel = $this->createMock(HttpKernelInterface::class);
        $kernel->expects($this->once())->method('handle')->willReturn($response);
        $httpUtils = $this->createMock(HttpUtils::class);
        $httpUtils->expects($this->once())->method('createRequest')->willReturn(Request::create('/error'));

        $event = $this->createEvent(new AccessDeniedException(), $kernel);
        $this->createExceptionListener(null, $this->createTrustResolver(true), $httpUtils, null, '/error')->onKernelException($event);

        $this->assertSame($response, $event->getResponse());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testResponseOfTheLazyFirewallIsPrivate()
    {
        $response = (new Response('Login'))->setPublic();

        $event = $this->createEvent(new LazyResponseException($response));
        $this->createExceptionListener()->onKernelException($event);

        $this->assertSame($response, $event->getResponse());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public static function getAccessDeniedExceptionProvider()
    {
        return [
            [new AccessDeniedException()],
            [new \LogicException('random', 0, $e = new AccessDeniedException()), $e],
            [new \LogicException('random', 0, $e = new AccessDeniedException('embed', new AccessDeniedException())), $e],
            [new \LogicException('random', 0, $e = new AccessDeniedException('embed', new AuthenticationException())), $e],
            [new AccessDeniedException('random', new \LogicException())],
        ];
    }

    public function testTargetPathIsSavedForAnEntryPointThatStartsAnAuthentication()
    {
        $event = $this->createEvent(new AuthenticationException(), null, $session = new Session(new MockArraySessionStorage()));

        $this->createExceptionListener(null, null, null, $this->createEntryPoint())->onKernelException($event);

        $this->assertSame('http://localhost/', $session->get('_security.key.target_path'));
    }

    public function testRedirectEntryPointSavesTheTargetPath()
    {
        $event = $this->createEvent(new AuthenticationException(), null, $session = new Session(new MockArraySessionStorage()));
        $httpUtils = new HttpUtils();

        $this->createExceptionListener(null, null, $httpUtils, new RedirectAuthenticationEntryPoint($httpUtils, '/login'))->onKernelException($event);

        $this->assertSame('http://localhost/login', $event->getResponse()->getTargetUrl());
        $this->assertSame('http://localhost/', $session->get('_security.key.target_path'));
    }

    public function testNoTargetPathIsSavedForAnEntryPointThatOnlyStandsIn()
    {
        $entryPoint = $this->createMock(FallbackAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())->method('start')->willReturn(new Response(null, 401));

        $event = $this->createEvent(new AuthenticationException(), null, $session = new Session(new MockArraySessionStorage()));

        $this->createExceptionListener(null, null, null, $entryPoint)->onKernelException($event);

        $this->assertFalse($session->isStarted());
        $this->assertNull($session->get('_security.key.target_path'));
    }

    private function createEntryPoint(?Response $response = null)
    {
        $entryPoint = $this->createMock(AuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())->method('start')->willReturn($response ?? new Response('OK'));

        return $entryPoint;
    }

    private function createTrustResolver($fullFledged)
    {
        $trustResolver = $this->createMock(AuthenticationTrustResolverInterface::class);
        $trustResolver->expects($this->once())->method('isFullFledged')->willReturn($fullFledged);

        return $trustResolver;
    }

    private function createEvent(\Exception $exception, $kernel = null, ?Session $session = null)
    {
        $kernel ??= $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        if (null !== $session) {
            $request->setSession($session);
        }

        return new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception);
    }

    private function createExceptionListener(?TokenStorageInterface $tokenStorage = null, ?AuthenticationTrustResolverInterface $trustResolver = null, ?HttpUtils $httpUtils = null, ?AuthenticationEntryPointInterface $authenticationEntryPoint = null, $errorPage = null, ?AccessDeniedHandlerInterface $accessDeniedHandler = null, ?ReAuthenticationEntryPointInterface $reAuthenticationEntryPoint = null)
    {
        return new ExceptionListener(
            $tokenStorage ?? new TokenStorage(),
            $trustResolver ?? $this->createStub(AuthenticationTrustResolverInterface::class),
            $httpUtils ?? new HttpUtils(),
            'key',
            $authenticationEntryPoint,
            $errorPage,
            $accessDeniedHandler,
            null,
            false,
            $reAuthenticationEntryPoint
        );
    }

    private function createFullFledgedTrustResolver(): AuthenticationTrustResolverInterface
    {
        $trustResolver = $this->createMock(AuthenticationTrustResolverInterface::class);
        $trustResolver->expects($this->once())->method('isFullFledged')->willReturn(true);

        return $trustResolver;
    }

    private function createTokenStorageWithAToken(): TokenStorageInterface
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('wouter', 'password', ['ROLE_USER']), 'key', ['ROLE_USER']));

        return $tokenStorage;
    }

    private function decide(array $attributes, NestingVoter ...$voters): AccessDeniedException
    {
        return $this->decideFor($this->createTokenStorageWithAToken()->getToken(), $attributes, ...$voters);
    }

    private function decideFor(TokenInterface $token, array $attributes, NestingVoter ...$voters): AccessDeniedException
    {
        $decisionManager = new AccessDecisionManager([new AuthenticatedVoter(new AuthenticationTrustResolver()), new RoleVoter(), ...$voters]);

        foreach ($voters as $voter) {
            $voter->decisionManager = $decisionManager;
        }

        $accessDecision = new AccessDecision();
        $accessDecision->isGranted = $decisionManager->decide($token, $attributes, null, $accessDecision, true);

        $exception = new AccessDeniedException($accessDecision->getMessage());
        $exception->setAttributes($attributes);
        $exception->setAccessDecision($accessDecision);

        return $exception;
    }

    public function testReAuthenticationEntryPointStartsOnAStaleAuthentication()
    {
        $exception = $this->decide([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->with($this->anything(), $this->isInstanceOf(TokenInterface::class))
            ->willReturn(new Response('Confirm your password', 200));

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertSame('Confirm your password', $event->getResponse()->getContent());
    }

    public function testResponseOfTheReAuthenticationEntryPointIsPrivate()
    {
        $response = new Response('Confirm your password')->setPublic();
        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())->method('startReAuthentication')->willReturn($response);

        $event = $this->createEvent($this->decide([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]));
        $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint)->onKernelException($event);

        $this->assertSame($response, $event->getResponse());
        $this->assertTrue($response->headers->hasCacheControlDirective('private'));
        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
    }

    public function testAnExceptionOfTheReAuthenticationEntryPointIsHandled()
    {
        $exception = new AuthenticationException('The provider cannot be reached.');
        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())->method('startReAuthentication')->willThrowException($exception);

        $event = $this->createEvent($this->decide([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]));
        $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint)->onKernelException($event);

        $this->assertFalse($event->hasResponse());
        $this->assertSame($exception, $event->getThrowable());
    }

    public function testReAuthenticationEntryPointStartsWhenTheDeniedAttributeIsABackedEnum()
    {
        $exception = $this->decide([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]);
        $exception->setAttributes([DummyAuthentication::Recent]);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->willReturn(new Response('Confirm your password', 200));

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertSame('Confirm your password', $event->getResponse()->getContent());
    }

    public function testReAuthenticationEntryPointStartsWhenAVeryRecentAuthenticationIsRequired()
    {
        $exception = $this->decide([AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY]);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->willReturn(new Response('Confirm your password', 200));

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertSame('Confirm your password', $event->getResponse()->getContent());
    }

    public function testTheDeniedAttributeIsNamedOnTheRequestStartingTheReAuthentication()
    {
        $exception = $this->decide([AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY]);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->willReturnCallback(function (Request $request): Response {
                $this->assertSame(AuthenticatedVoter::IS_AUTHENTICATED_VERY_RECENTLY, $request->attributes->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));

                return new Response('Confirm your password', 200);
            });

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertSame('Confirm your password', $event->getResponse()->getContent());
    }

    public function testTheFirewallEntryPointIsUsedWhenItCanReAuthenticate()
    {
        $exception = $this->decide([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]);
        $event = $this->createEvent($exception);

        // an entry point implementing both contracts needs no extra configuration; one
        // that only implements AuthenticationEntryPointInterface is never picked up,
        // which is what stops a plain login page from looping
        $entryPoint = $this->createMock(ReAuthenticatingEntryPoint::class);
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->willReturn(new Response('Confirm your password', 200));

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertSame('Confirm your password', $event->getResponse()->getContent());
    }

    public function testAPlainFirewallEntryPointIsNotUsedToReAuthenticate()
    {
        $exception = $this->decide([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(AuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->never())->method('start');

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertInstanceOf(AccessDeniedHttpException::class, $event->getThrowable());
    }

    public function testReAuthenticationEntryPointIsNotStartedForAnUnrelatedDenial()
    {
        $exception = $this->decide(['ROLE_ADMIN']);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->never())->method('startReAuthentication');

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertInstanceOf(AccessDeniedHttpException::class, $event->getThrowable());
        $this->assertFalse($event->getRequest()->attributes->has(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));
    }

    public function testAnAttributeOfTheApplicationStartsTheReAuthenticationWhenItsVoterSaysSo()
    {
        $event = $this->createEvent($this->decide(['IS_PASSKEY'], new NestingVoter('IS_PASSKEY', static function (AccessDecisionManagerInterface $decisionManager, TokenInterface $token, Vote $vote): bool {
            $vote->requestReAuthentication('IS_PASSKEY');

            return false;
        })));

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->willReturnCallback(function (Request $request): Response {
                $this->assertSame('IS_PASSKEY', $request->attributes->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));

                return new Response('Use your passkey', 200);
            });

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertSame('Use your passkey', $event->getResponse()->getContent());
    }

    public function testAVoterCheckingARoleFirstStillStartsTheReAuthentication()
    {
        $event = $this->createEvent($this->decide(['IS_PASSKEY'], new NestingVoter('IS_PASSKEY', static function (AccessDecisionManagerInterface $decisionManager, TokenInterface $token, Vote $vote): bool {
            if ($decisionManager->decide($token, ['ROLE_ADMIN'])) {
                return true;
            }

            $vote->requestReAuthentication('IS_PASSKEY');

            return false;
        })));

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->willReturn(new Response('Use your passkey', 200));

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertSame('Use your passkey', $event->getResponse()->getContent());
    }

    public function testAFlagFromACheckNestedInAVoterDoesNotStartTheReAuthentication()
    {
        $event = $this->createEvent($this->decide(['CAN_DELETE_ACCOUNT'], new NestingVoter('CAN_DELETE_ACCOUNT', static function (AccessDecisionManagerInterface $decisionManager, TokenInterface $token): bool {
            $decisionManager->decide($token, [AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]);

            return false;
        })));

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->never())->method('startReAuthentication');

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertInstanceOf(AccessDeniedHttpException::class, $event->getThrowable());
    }

    public function testADenialWhoseVoteRequestedNoReAuthenticationIsLogged()
    {
        $exception = $this->decide(['IS_PASSKEY'], new NestingVoter('IS_PASSKEY', static fn (): bool => false));
        $event = $this->createEvent($exception);

        $logger = new class extends AbstractLogger {
            public array $logs = [];

            public function log($level, $message, array $context = []): void
            {
                $this->logs[] = [$level, $message, $context];
            }
        };

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->never())->method('startReAuthentication');

        $listener = new ExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), new HttpUtils(), 'key', null, null, null, $logger, false, $entryPoint);
        $listener->onKernelException($event);

        $this->assertContains([LogLevel::DEBUG, 'Access denied, the user is neither anonymous, nor remember-me, nor asked to re-authenticate.', ['exception' => $exception]], $logger->logs);
    }

    #[DataProvider('provideCompositeAttributes')]
    public function testACheckMadeByAnExpressionOrAClosureStartsTheReAuthenticationItsVoteRequested(\Closure $attribute)
    {
        $tokenStorage = $this->createTokenStorageWithAToken();
        $voters = new \ArrayObject([new AuthenticatedVoter(new AuthenticationTrustResolver()), new RoleVoter()]);
        $decisionManager = new AccessDecisionManager($voters);
        $authorizationChecker = new AuthorizationChecker($tokenStorage, $decisionManager);
        $voters[] = new ExpressionVoter(new ExpressionLanguage(), new AuthenticationTrustResolver(), $authorizationChecker);
        $voters[] = new ClosureVoter($authorizationChecker);

        $attribute = $attribute();
        $accessDecision = new AccessDecision();
        $accessDecision->isGranted = $authorizationChecker->isGranted($attribute, null, $accessDecision);
        $exception = new AccessDeniedException($accessDecision->getMessage());
        $exception->setAttributes([$attribute]);
        $exception->setAccessDecision($accessDecision);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->willReturnCallback(function (Request $request): Response {
                $this->assertSame(AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY, $request->attributes->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));

                return new Response('Confirm your password', 200);
            });

        $listener = $this->createExceptionListener($tokenStorage, $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertSame('Confirm your password', $event->getResponse()->getContent());
    }

    public static function provideCompositeAttributes(): iterable
    {
        yield 'allow_if' => [static fn () => new Expression("is_granted('ROLE_USER') and is_recently_authenticated()")];
        yield 'closure' => [static fn () => static fn (IsGrantedContext $context): bool => $context->isGranted('ROLE_USER') && $context->isAuthenticatedRecently()];
    }

    #[DataProvider('provideDenialsARememberedUserCanReAuthenticateFor')]
    public function testARememberedUserIsAskedToReAuthenticateWhenTheVoteAsksForIt(string $attribute, NestingVoter ...$voters)
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token = new RememberMeToken(new InMemoryUser('wouter', 'password', ['ROLE_USER']), 'key'));
        $event = $this->createEvent($this->decideFor($token, [$attribute], ...$voters), null, $session = new Session(new MockArraySessionStorage()));

        $entryPoint = $this->createMock(ReAuthenticatingEntryPoint::class);
        $entryPoint->method('start')->willReturn(new Response('Log in', 302));
        $entryPoint->expects($this->once())
            ->method('startReAuthentication')
            ->with($this->anything(), $this->identicalTo($token))
            ->willReturnCallback(function (Request $request) use ($attribute): Response {
                $this->assertSame($attribute, $request->attributes->get(SecurityRequestAttributes::RE_AUTHENTICATION_ATTRIBUTE));

                return new Response('Confirm your password', 200);
            });

        $this->createExceptionListener($tokenStorage, new AuthenticationTrustResolver(), null, $entryPoint)->onKernelException($event);

        $this->assertSame('Confirm your password', $event->getResponse()->getContent());
        $this->assertSame('http://localhost/', $session->get('_security.key.target_path'));
    }

    public static function provideDenialsARememberedUserCanReAuthenticateFor(): iterable
    {
        yield 'fully' => [AuthenticatedVoter::IS_AUTHENTICATED_FULLY];
        yield 'recently' => [AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY];
        yield 'an attribute of the application' => ['IS_PASSKEY', new NestingVoter('IS_PASSKEY', static function (AccessDecisionManagerInterface $decisionManager, TokenInterface $token, Vote $vote): bool {
            $vote->requestReAuthentication('IS_PASSKEY');

            return false;
        })];
    }

    #[DataProvider('provideDenialsOnlyALoginCanCure')]
    public function testTheLoginStartsWhenNoReAuthenticationCanCureTheDenial(?TokenInterface $token, string $attribute)
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($token);
        $event = $this->createEvent($this->decideFor($token ?? new NullToken(), [$attribute]));

        $entryPoint = $this->createMock(ReAuthenticatingEntryPoint::class);
        $entryPoint->expects($this->never())->method('startReAuthentication');
        $entryPoint->expects($this->once())->method('start')->willReturn(new Response('Log in', 302));

        $this->createExceptionListener($tokenStorage, new AuthenticationTrustResolver(), null, $entryPoint)->onKernelException($event);

        $this->assertSame('Log in', $event->getResponse()->getContent());
    }

    public static function provideDenialsOnlyALoginCanCure(): iterable
    {
        $rememberMeToken = new RememberMeToken(new InMemoryUser('wouter', 'password', ['ROLE_USER']), 'key');

        yield 'a role the remembered user lacks' => [$rememberMeToken, 'ROLE_ADMIN'];
        yield 'fully when anonymous' => [null, AuthenticatedVoter::IS_AUTHENTICATED_FULLY];
        yield 'recently when anonymous' => [null, AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY];
    }

    public function testOnlyARememberMeTokenIsAskedToReAuthenticateAmongTheTokensThatAreNotFullFledged()
    {
        $tokenStorage = $this->createTokenStorageWithAToken();
        $event = $this->createEvent($this->decide([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]));

        // such as a token waiting for a second factor, which proving the password again does not cure
        $trustResolver = new class extends AuthenticationTrustResolver {
            public function isFullFledged(?TokenInterface $token = null): bool
            {
                return false;
            }
        };

        $entryPoint = $this->createMock(ReAuthenticatingEntryPoint::class);
        $entryPoint->expects($this->never())->method('startReAuthentication');
        $entryPoint->expects($this->once())->method('start')->willReturn(new Response('Log in', 302));

        $this->createExceptionListener($tokenStorage, $trustResolver, null, $entryPoint)->onKernelException($event);

        $this->assertSame('Log in', $event->getResponse()->getContent());
    }

    public function testReAuthenticationEntryPointIsNotStartedWithoutTheDecision()
    {
        $exception = new AccessDeniedException();
        $exception->setAttributes([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY]);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->never())->method('startReAuthentication');

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertInstanceOf(AccessDeniedHttpException::class, $event->getThrowable());
    }

    public function testReAuthenticationEntryPointIsNotStartedWhenAnotherAttributeMayHaveFailed()
    {
        // an access_control rule is decided on all of its roles at once, so this denial
        // does not say which attribute failed and re-authenticating may not help
        $accessDecision = new AccessDecision();
        $accessDecision->votes[] = $vote = new Vote();
        $vote->result = VoterInterface::ACCESS_DENIED;
        $vote->requestReAuthentication(AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY);
        $exception = new AccessDeniedException();
        $exception->setAttributes([AuthenticatedVoter::IS_AUTHENTICATED_RECENTLY, 'ROLE_ADMIN']);
        $exception->setAccessDecision($accessDecision);
        $event = $this->createEvent($exception);

        $entryPoint = $this->createMock(ReAuthenticationEntryPointInterface::class);
        $entryPoint->expects($this->never())->method('startReAuthentication');

        $listener = $this->createExceptionListener($this->createTokenStorageWithAToken(), $this->createFullFledgedTrustResolver(), null, null, null, null, $entryPoint);
        $listener->onKernelException($event);

        $this->assertInstanceOf(AccessDeniedHttpException::class, $event->getThrowable());
    }
}

enum DummyAuthentication: string
{
    case Recent = 'IS_AUTHENTICATED_RECENTLY';
}

interface ReAuthenticatingEntryPoint extends AuthenticationEntryPointInterface, ReAuthenticationEntryPointInterface
{
}

/**
 * A voter of the application, which can check other attributes through the decision manager deciding its own.
 */
final class NestingVoter extends Voter
{
    public AccessDecisionManagerInterface $decisionManager;

    public function __construct(
        private string $attribute,
        private \Closure $vote,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $this->attribute === $attribute;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return ($this->vote)($this->decisionManager, $token, $vote);
    }
}
