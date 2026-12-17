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

use Doctrine\Persistence\Proxy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\RememberMeToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\UsageTrackingTokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\DisabledException;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Event\CheckRefreshedUserEvent;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Symfony\Component\Security\Http\Firewall\ContextListener;
use Symfony\Component\Security\Http\Tests\Fixtures\CustomUser;
use Symfony\Component\Security\Http\Tests\Fixtures\LazyDoctrinePersistenceUser;
use Symfony\Component\Security\Http\Tests\Fixtures\LazyVarExporterUser;
use Symfony\Component\Security\Http\Tests\Fixtures\NullUserToken;
use Symfony\Component\VarExporter\LazyObjectInterface;
use Symfony\Contracts\Service\ServiceLocatorTrait;

class ContextListenerTest extends TestCase
{
    public function testItRequiresContextKey()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('$contextKey must not be empty');
        new ContextListener(
            new TokenStorage(),
            [],
            ''
        );
    }

    public function testUserProvidersNeedToImplementAnInterface()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('User provider "stdClass" must implement "Symfony\Component\Security\Core\User\UserProviderInterface');
        $this->handleEventWithPreviousSession([new \stdClass()]);
    }

    public function testTokenReturnsNullUser()
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new NullUserToken());

        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize($tokenStorage->getToken()));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $listener = new ContextListener($tokenStorage, [], 'context_key');

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Cannot authenticate a "Symfony\Component\Security\Http\Tests\Fixtures\NullUserToken" token because it doesn\'t store a user.');

        $listener->authenticate(new RequestEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        ));
    }

    public function testOnKernelResponseWillAddSession()
    {
        $session = $this->runSessionOnKernelResponse(
            new UsernamePasswordToken(new InMemoryUser('test1', 'pass1'), 'phpunit', ['ROLE_USER']),
            null
        );

        $token = unserialize($session->get('_security_session'));
        $this->assertInstanceOf(UsernamePasswordToken::class, $token);
        $this->assertEquals('test1', $token->getUserIdentifier());
    }

    public function testOnKernelResponseWillReplaceSession()
    {
        $session = $this->runSessionOnKernelResponse(
            new UsernamePasswordToken(new InMemoryUser('test1', 'pass1'), 'phpunit', ['ROLE_USER']),
            'C:10:"serialized"'
        );

        $token = unserialize($session->get('_security_session'));
        $this->assertInstanceOf(UsernamePasswordToken::class, $token);
        $this->assertEquals('test1', $token->getUserIdentifier());
    }

    public function testOnKernelResponseInitializesNativeLazyUser()
    {
        $initialized = false;
        $user = (new \ReflectionClass(InMemoryUser::class))->newLazyGhost(
            static function (InMemoryUser $u) use (&$initialized): void {
                $u->__construct('test', 'pass');
                $initialized = true;
            },
            \ReflectionClass::SKIP_INITIALIZATION_ON_SERIALIZE,
        );

        $this->runSessionOnKernelResponse(new UsernamePasswordToken($user, 'phpunit', ['ROLE_USER']));

        $this->assertTrue($initialized);
    }

    public function testOnKernelResponseInitializesDoctrinePersistenceProxyUser()
    {
        if (!interface_exists(Proxy::class)) {
            $this->markTestSkipped('"doctrine/persistence" is not installed.');
        }

        $user = new LazyDoctrinePersistenceUser();
        $this->assertFalse($user->initialized);

        $this->runSessionOnKernelResponse(new UsernamePasswordToken($user, 'phpunit', ['ROLE_USER']));

        $this->assertTrue($user->initialized);
    }

    public function testOnKernelResponseInitializesVarExporterLazyUser()
    {
        if (!interface_exists(LazyObjectInterface::class)) {
            $this->markTestSkipped('"symfony/var-exporter" is not installed.');
        }

        $user = new LazyVarExporterUser();
        $this->assertFalse($user->initialized);

        $this->runSessionOnKernelResponse(new UsernamePasswordToken($user, 'phpunit', ['ROLE_USER']));

        $this->assertTrue($user->initialized);
    }

    public function testOnKernelResponseWillRemoveSession()
    {
        $session = $this->runSessionOnKernelResponse(
            null,
            'C:10:"serialized"'
        );

        $this->assertFalse($session->has('_security_session'));
    }

    public function testOnKernelResponseWithoutSession()
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('test1', 'pass1'), 'phpunit', ['ROLE_USER']));
        $request = new Request();
        $request->attributes->set('_security_firewall_run', '_security_session');
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $event = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response()
        );

        $listener = new ContextListener($tokenStorage, [], 'session', null, new EventDispatcher());
        $listener->onKernelResponse($event);

        $this->assertTrue($session->isStarted());
    }

    public function testOnKernelResponseWithoutSessionNorToken()
    {
        $request = new Request();
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $event = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response()
        );

        $listener = new ContextListener(new TokenStorage(), [], 'session', null, new EventDispatcher());
        $listener->onKernelResponse($event);

        $this->assertFalse($session->isStarted());
    }

    #[DataProvider('provideInvalidToken')]
    public function testInvalidTokenInSession($token)
    {
        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $session = new Session(new MockArraySessionStorage('SESSIONNAME'));
        $session->set('_security_key123', $token);
        $request = new Request([], [], [], ['SESSIONNAME' => true]);
        $request->setSession($session);

        $tokenStorage->expects($this->once())
            ->method('setToken')
            ->with(null);

        $listener = new ContextListener($tokenStorage, [], 'key123');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }

    #[DataProvider('provideSessionValuesHoldingSecrets')]
    public function testInvalidTokenInSessionIsNotCopiedIntoTheLogs(string $sessionValue)
    {
        $session = new Session(new MockArraySessionStorage('SESSIONNAME'));
        $session->set('_security_key123', $sessionValue);
        $request = new Request([], [], [], ['SESSIONNAME' => true]);
        $request->setSession($session);

        $logged = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message, array $context) use (&$logged): void {
            unset($context['exception']);
            $logged[] = $context;
        });

        $listener = new ContextListener(new TokenStorage(), [], 'key123', $logger);
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertCount(1, $logged);
        $this->assertStringNotContainsString('$2y$13$hash', json_encode($logged));
    }

    public static function provideSessionValuesHoldingSecrets()
    {
        yield 'not unserializable' => ['O:8:"NotFound":1:{s:8:"password";s:11:"$2y$13$hash";}'];
        yield 'not a token' => [serialize(['password' => '$2y$13$hash'])];
    }

    public static function provideInvalidToken()
    {
        return [
            ['foo'],
            ['O:8:"NotFound":0:{}'],
            [serialize(new \__PHP_Incomplete_Class())],
            [serialize(null)],
            [null],
        ];
    }

    public function testHandleRemovesTokenIfNoPreviousSessionWasFound()
    {
        $request = new Request();

        $tokenStorage = $this->createMock(TokenStorageInterface::class);
        $tokenStorage->expects($this->once())->method('setToken')->with(null);

        $listener = new ContextListener($tokenStorage, [], 'key123');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
    }

    public function testIfTokenIsDeauthenticated()
    {
        $refreshedUser = new InMemoryUser('foobar', 'baz');
        $tokenStorage = $this->handleEventWithPreviousSession([new NotSupportingUserProvider(true), new NotSupportingUserProvider(false), new SupportingUserProvider($refreshedUser)]);

        $this->assertNull($tokenStorage->getToken());
    }

    public function testDeauthenticatedEventCarriesTheReasonAndProviderWhenTheUserChanged()
    {
        $event = $this->dispatchTokenDeauthenticatedEvent([new NotSupportingUserProvider(true), new SupportingUserProvider(new InMemoryUser('foobar', 'baz'))]);

        $this->assertSame('the user has changed', $event->getReason());
        $this->assertSame([SupportingUserProvider::class], $event->getProviderClasses());
    }

    public function testDeauthenticatedEventAggregatesEveryProviderThatSawAChange()
    {
        $event = $this->dispatchTokenDeauthenticatedEvent([
            new SupportingUserProvider(new InMemoryUser('foobar', 'baz')),
            new SupportingUserProvider(new InMemoryUser('foobar', 'qux')),
        ]);

        $this->assertSame('the user has changed', $event->getReason());
        $this->assertSame([SupportingUserProvider::class, SupportingUserProvider::class], $event->getProviderClasses());
    }

    public function testDeauthenticatedEventCarriesTheReasonAndProvidersWhenTheUserWasNotFound()
    {
        $event = $this->dispatchTokenDeauthenticatedEvent([new SupportingUserProvider(), new SupportingUserProvider()]);

        $this->assertSame('the user could not be found by any user provider', $event->getReason());
        $this->assertSame([SupportingUserProvider::class, SupportingUserProvider::class], $event->getProviderClasses());
    }

    public function testUserChangedTakesPrecedenceOverUserNotFoundInTheDeauthenticatedEvent()
    {
        $event = $this->dispatchTokenDeauthenticatedEvent([new SupportingUserProvider(), new SupportingUserProvider(new InMemoryUser('foobar', 'baz'))]);

        // only the provider that detected the change is reported, not the one that did not find the user
        $this->assertSame('the user has changed', $event->getReason());
        $this->assertSame([SupportingUserProvider::class], $event->getProviderClasses());
    }

    public function testTokenIsNotDeauthenticatedOnUserChangeIfNotAnInstanceOfAbstractToken()
    {
        $tokenStorage = new TokenStorage();
        $refreshedUser = new InMemoryUser('changed', 'baz');

        $token = new CustomToken(new InMemoryUser('original', 'foo'), ['ROLE_FOO']);

        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize($token));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $listener = new ContextListener($tokenStorage, [new NotSupportingUserProvider(true), new NotSupportingUserProvider(false), new SupportingUserProvider($refreshedUser)], 'context_key');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertInstanceOf(CustomToken::class, $tokenStorage->getToken());
        $this->assertSame($refreshedUser, $tokenStorage->getToken()->getUser());
    }

    public function testIfTokenIsNotDeauthenticated()
    {
        $badRefreshedUser = new InMemoryUser('foobar', 'baz');
        $goodRefreshedUser = new InMemoryUser('foobar', 'bar');
        $tokenStorage = $this->handleEventWithPreviousSession([new SupportingUserProvider($badRefreshedUser), new SupportingUserProvider($goodRefreshedUser)], $goodRefreshedUser);
        $this->assertSame($goodRefreshedUser, $tokenStorage->getToken()->getUser());
    }

    public function testTokenIsDeauthenticatedWhenAListenerReportsTheUserAsChanged()
    {
        [$tokenStorage] = $this->refreshUserWithListener(static fn (CheckRefreshedUserEvent $event) => $event->setUserChanged(true));

        $this->assertNull($tokenStorage->getToken());
    }

    public function testTheDeauthenticatedEventCarriesTheExceptionAListenerGave()
    {
        $exception = new DisabledException('User account is disabled.');

        [, $deauthenticatedEvent] = $this->refreshUserWithListener(static fn (CheckRefreshedUserEvent $event) => $event->setUserChanged(true, $exception));

        $this->assertSame($exception, $deauthenticatedEvent->getException());
        $this->assertSame('User account is disabled.', $deauthenticatedEvent->getReason());
    }

    public function testTheDeauthenticationReasonFallsBackToTheMessageKeyOfTheException()
    {
        [, $deauthenticatedEvent] = $this->refreshUserWithListener(static fn (CheckRefreshedUserEvent $event) => $event->setUserChanged(true, new DisabledException()));

        $this->assertSame('Account is disabled.', $deauthenticatedEvent->getReason());
    }

    public function testAListenerCanKeepATokenTheBuiltInChecksReportedAsChanged()
    {
        [$tokenStorage] = $this->refreshUserWithListener(
            static fn (CheckRefreshedUserEvent $event) => $event->setUserChanged(false),
            new InMemoryUser('foo', 'baz'),
        );

        $this->assertSame('foo', $tokenStorage->getToken()->getUserIdentifier());
    }

    public function testALaterListenerConfirmingTheChangeKeepsTheExceptionAnEarlierOneGave()
    {
        $exception = new DisabledException('User account is disabled.');

        [, $deauthenticatedEvent] = $this->refreshUserWithListener([
            static fn (CheckRefreshedUserEvent $event) => $event->setUserChanged(true, $exception),
            static fn (CheckRefreshedUserEvent $event) => $event->setUserChanged(true),
        ]);

        $this->assertSame($exception, $deauthenticatedEvent->getException());
    }

    public function testTheEventIsDispatchedForBothUsersOfASwitchUserToken()
    {
        $impersonated = new InMemoryUser('user', 'pass', ['ROLE_USER']);
        $impersonator = new InMemoryUser('admin', 'pass', ['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH']);
        $originalToken = new UsernamePasswordToken($impersonator, 'context_key', $impersonator->getRoles());

        $refreshedUsers = [];
        [$tokenStorage] = $this->refreshUserWithListener(
            static function (CheckRefreshedUserEvent $event) use (&$refreshedUsers): void {
                $refreshedUsers[] = $event->getRefreshedUser()->getUserIdentifier();
            },
            null,
            new SwitchUserToken($impersonated, 'context_key', $impersonated->getRoles(), $originalToken),
        );

        // refreshUser() recurses into the original token, so the impersonator is seen first
        $this->assertSame(['admin', 'user'], $refreshedUsers);
        $this->assertInstanceOf(SwitchUserToken::class, $tokenStorage->getToken());
    }

    public function testTheEventIsSeededWithTheVerdictOfTheBuiltInChecks()
    {
        $verdicts = [];
        $collectVerdict = static function (CheckRefreshedUserEvent $event) use (&$verdicts): void {
            $verdicts[] = $event->isUserChanged();
        };

        $this->refreshUserWithListener($collectVerdict);
        $this->refreshUserWithListener($collectVerdict, new InMemoryUser('foo', 'baz'));

        $this->assertSame([false, true], $verdicts);
    }

    public function testTheEventCarriesTheTokenAndBothUsers()
    {
        $refreshedUser = new InMemoryUser('foo', 'bar');
        $checkEvent = null;

        $this->refreshUserWithListener(static function (CheckRefreshedUserEvent $event) use (&$checkEvent): void {
            $checkEvent = $event;
        }, $refreshedUser);

        $this->assertInstanceOf(UsernamePasswordToken::class, $checkEvent->getToken());
        $this->assertSame('foo', $checkEvent->getOriginalUser()->getUserIdentifier());
        $this->assertSame($refreshedUser, $checkEvent->getRefreshedUser());
    }

    public function testSwitchUserTokenIsNotDeauthenticated()
    {
        $impersonated = new CustomUser('user', ['ROLE_USER'], 'pass', false);
        $impersonator = new CustomUser('admin', ['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH'], 'pass', false);
        $originalToken = new UsernamePasswordToken($impersonator, 'context_key', $impersonator->getRoles());
        $token = new SwitchUserToken($impersonated, 'context_key', $impersonated->getRoles(), $originalToken);

        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize($token));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $provider = new class($impersonated, $impersonator) implements UserProviderInterface {
            public function __construct(
                private CustomUser $impersonated,
                private CustomUser $impersonator,
            ) {
            }

            public function loadUserByIdentifier(string $identifier): UserInterface
            {
                return $this->impersonator->getUserIdentifier() === $identifier ? $this->impersonator : $this->impersonated;
            }

            public function refreshUser(UserInterface $user): UserInterface
            {
                return $this->loadUserByIdentifier($user->getUserIdentifier());
            }

            public function supportsClass(string $class): bool
            {
                return CustomUser::class === $class;
            }
        };

        $tokenStorage = new TokenStorage();
        $listener = new ContextListener($tokenStorage, [$provider], 'context_key');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertInstanceOf(SwitchUserToken::class, $tokenStorage->getToken());
        $this->assertSame($impersonated, $tokenStorage->getToken()->getUser());
    }

    public function testImpersonatorIsRefreshed()
    {
        $tokenStorage = new TokenStorage();
        $userProvider = new RefreshTrackingUserProvider([
            'admin' => ['password' => 'admin-pass', 'roles' => ['ROLE_ADMIN']],
            'user' => ['password' => 'user-pass', 'roles' => ['ROLE_USER']],
        ]);

        $originalToken = new UsernamePasswordToken(new InMemoryUser('admin', 'admin-pass', ['ROLE_ADMIN']), 'context_key', ['ROLE_ADMIN']);
        $token = new SwitchUserToken(new InMemoryUser('user', 'user-pass', ['ROLE_USER']), 'context_key', ['ROLE_USER', 'ROLE_PREVIOUS_ADMIN'], $originalToken);

        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize($token));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $listener = new ContextListener($tokenStorage, [$userProvider], 'context_key');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertSame(['admin', 'user'], $userProvider->refreshedIdentifiers);
        $this->assertInstanceOf(SwitchUserToken::class, $tokenStorage->getToken());
        $this->assertSame('user', $tokenStorage->getToken()->getUserIdentifier());
        $this->assertSame('admin', $tokenStorage->getToken()->getOriginalToken()->getUserIdentifier());
    }

    public function testTokenIsDeauthenticatedWhenImpersonatorHasChanged()
    {
        $tokenStorage = new TokenStorage();
        $userProvider = new InMemoryUserProvider([
            'admin' => ['password' => 'admin-pass', 'roles' => ['ROLE_ADMIN'], 'enabled' => false],
            'user' => ['password' => 'user-pass', 'roles' => ['ROLE_USER']],
        ]);

        $originalToken = new UsernamePasswordToken(new InMemoryUser('admin', 'admin-pass', ['ROLE_ADMIN']), 'context_key', ['ROLE_ADMIN']);
        $token = new SwitchUserToken(new InMemoryUser('user', 'user-pass', ['ROLE_USER']), 'context_key', ['ROLE_USER', 'ROLE_PREVIOUS_ADMIN'], $originalToken);

        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize($token));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $listener = new ContextListener($tokenStorage, [$userProvider], 'context_key');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertNull($tokenStorage->getToken());
    }

    public function testTryAllUserProvidersUntilASupportingUserProviderIsFound()
    {
        $refreshedUser = new InMemoryUser('foobar', 'baz');
        $tokenStorage = $this->handleEventWithPreviousSession([new NotSupportingUserProvider(true), new NotSupportingUserProvider(false), new SupportingUserProvider($refreshedUser)], $refreshedUser);

        $this->assertSame($refreshedUser, $tokenStorage->getToken()->getUser());
    }

    public function testNextSupportingUserProviderIsTriedIfPreviousSupportingUserProviderDidNotLoadTheUser()
    {
        $refreshedUser = new InMemoryUser('foobar', 'baz');
        $tokenStorage = $this->handleEventWithPreviousSession([new NotSupportingUserProvider(true), new NotSupportingUserProvider(false), new SupportingUserProvider($refreshedUser)], $refreshedUser);

        $this->assertSame($refreshedUser, $tokenStorage->getToken()->getUser());
    }

    public function testTokenIsSetToNullIfNoUserWasLoadedByTheRegisteredUserProviders()
    {
        $tokenStorage = $this->handleEventWithPreviousSession([new NotSupportingUserProvider(true), new NotSupportingUserProvider(false), new SupportingUserProvider()]);

        $this->assertNull($tokenStorage->getToken());
    }

    public function testRuntimeExceptionIsThrownIfNoSupportingUserProviderWasRegistered()
    {
        $this->expectException(\RuntimeException::class);
        $this->handleEventWithPreviousSession([new NotSupportingUserProvider(false), new NotSupportingUserProvider(true)]);
    }

    public function testAcceptsProvidersAsTraversable()
    {
        $refreshedUser = new InMemoryUser('foobar', 'baz');
        $tokenStorage = $this->handleEventWithPreviousSession(new \ArrayObject([new NotSupportingUserProvider(true), new NotSupportingUserProvider(false), new SupportingUserProvider($refreshedUser)]), $refreshedUser);

        $this->assertSame($refreshedUser, $tokenStorage->getToken()->getUser());
    }

    public function testWithPreviousNotStartedSession()
    {
        $session = new Session(new MockArraySessionStorage());

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $usageIndex = $session->getUsageIndex();

        $tokenStorage = new TokenStorage();
        $listener = new ContextListener($tokenStorage, [], 'context_key', null, null, null, $tokenStorage->getToken(...));
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertSame($usageIndex, $session->getUsageIndex());
    }

    public function testSessionIsNotReported()
    {
        $this->expectNotToPerformAssertions();

        $usageReporter = static function (): void {
            throw new \LogicException('This should not be called');
        };

        $session = new Session(new MockArraySessionStorage(), null, null, $usageReporter);

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $tokenStorage = new TokenStorage();

        $listener = new ContextListener($tokenStorage, [], 'context_key', null, null, null, $tokenStorage->getToken(...));
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $listener->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
    }

    public function testTheKernelResponseListenerIsNotRegisteredOnTheDispatcher()
    {
        $tokenStorage = new TokenStorage();

        $request = new Request();
        $session = new Session(new MockArraySessionStorage());
        $request->setSession($session);

        $dispatcher = new EventDispatcher();
        $httpKernel = $this->createStub(HttpKernelInterface::class);

        $listener = new ContextListener($tokenStorage, [], 'session', null, $dispatcher, null, $tokenStorage->getToken(...));

        $listener->authenticate(new RequestEvent($httpKernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->assertSame([], $dispatcher->getListeners());

        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('test1', 'pass1'), 'phpunit', ['ROLE_USER']));

        $listener->onKernelResponse(new ResponseEvent($httpKernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->assertSame([], $dispatcher->getListeners());
        $this->assertNotNull($session->get('_security_session'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    #[TestWith([null])]
    #[TestWith([true, null])]
    public function testNullOrHashedPasswordInSessionDoesntInvalidateTheToken(?bool $hashPassword, ?string $password = 'pass')
    {
        $user = new CustomUser('user', ['ROLE_USER'], $password, $hashPassword);

        $userProvider = $this->createMock(UserProviderInterface::class);
        $userProvider->expects($this->once())
            ->method('supportsClass')
            ->with(CustomUser::class)
            ->willReturn(true);
        $userProvider->expects($this->once())
            ->method('refreshUser')
            ->willReturn($user);

        $tokenStorage = $this->handleEventWithPreviousSession([$userProvider], $user);

        $this->assertInstanceOf(UsernamePasswordToken::class, $tokenStorage->getToken());
        $this->assertSame($user, $tokenStorage->getToken()->getUser());
    }

    #[TestWith(['other'])]
    #[TestWith([null])]
    public function testHashedPasswordInSessionInvalidatesTheTokenWhenThePasswordChanged(?string $refreshedPassword)
    {
        $user = new CustomUser('user', ['ROLE_USER'], 'pass', true);

        $userProvider = $this->createStub(UserProviderInterface::class);
        $userProvider->method('supportsClass')->willReturn(true);
        $userProvider->method('refreshUser')->willReturn(new CustomUser('user', ['ROLE_USER'], $refreshedPassword, true));

        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize(new UsernamePasswordToken($user, 'context_key', ['ROLE_USER'])));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $tokenStorage = new TokenStorage();
        $listener = new ContextListener($tokenStorage, [$userProvider], 'context_key');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertNull($tokenStorage->getToken());
    }

    public function testTokenIsNotStoredInANewSessionWhenTheSessionWasDestroyedAfterBeingSaved()
    {
        $storage = new StrictModeMockArraySessionStorage();
        [$listener, $request] = $this->authenticateFromSession($storage);
        $session = $request->getSession();
        $sessionId = $session->getId();

        $session->save();
        $storage->destroy();
        $this->onKernelResponse($listener, $request);

        $this->assertNotSame($sessionId, $session->getId());
        $this->assertSame([], $session->all());
    }

    public function testTokenIsNotStoredWhenTheSessionWasDestroyedAndStartedAgainDuringTheRequest()
    {
        $storage = new StrictModeMockArraySessionStorage();
        [$listener, $request] = $this->authenticateFromSession($storage);
        $session = $request->getSession();

        $session->save();
        $storage->destroy();
        $session->set('foo', 'bar');
        $this->onKernelResponse($listener, $request);

        $this->assertSame(['foo' => 'bar'], $session->all());
    }

    public function testTokenIsStoredWhenTheSessionWasSavedDuringTheRequest()
    {
        [$listener, $request, $tokenStorage] = $this->authenticateFromSession(new StrictModeMockArraySessionStorage());
        $session = $request->getSession();
        $sessionId = $session->getId();

        $session->save();
        $tokenStorage->getToken()->setAttribute('foo', 'bar');
        $usageIndex = $session->getUsageIndex();
        $this->onKernelResponse($listener, $request);

        $this->assertSame($sessionId, $session->getId());
        $this->assertSame($usageIndex, $session->getUsageIndex());
        $this->assertSame('bar', unserialize($session->get('_security_context_key'))->getAttribute('foo'));
    }

    public function testTokenIsStoredWhenTheSessionWasMigratedDuringTheRequest()
    {
        [$listener, $request, $tokenStorage] = $this->authenticateFromSession(new StrictModeMockArraySessionStorage());
        $session = $request->getSession();
        $sessionId = $session->getId();

        $session->migrate(true);
        $session->save();
        $tokenStorage->getToken()->setAttribute('foo', 'bar');
        $this->onKernelResponse($listener, $request);

        $this->assertNotSame($sessionId, $session->getId());
        $this->assertSame('bar', unserialize($session->get('_security_context_key'))->getAttribute('foo'));
    }

    public function testTokenIsStoredWhenTheSessionWasClearedDuringTheRequest()
    {
        [$listener, $request] = $this->authenticateFromSession(new StrictModeMockArraySessionStorage());
        $session = $request->getSession();

        $session->clear();
        $this->onKernelResponse($listener, $request);

        $this->assertSame('foo', unserialize($session->get('_security_context_key'))->getUserIdentifier());
    }

    #[DataProvider('provideTokenChanges')]
    public function testTokenSetDuringTheRequestIsStored(\Closure $changeToken, string $expectedClass, string $expectedUserIdentifier)
    {
        [$listener, $request, $tokenStorage] = $this->authenticateFromSession(new StrictModeMockArraySessionStorage(), new SwitchUserToken(new InMemoryUser('foo', 'bar'), 'context_key', ['ROLE_USER'], new UsernamePasswordToken(new InMemoryUser('admin', 'bar'), 'context_key', ['ROLE_ADMIN'])));
        $session = $request->getSession();

        $changeToken($session, $tokenStorage);
        $this->onKernelResponse($listener, $request);

        $token = unserialize($session->get('_security_context_key'));
        $this->assertInstanceOf($expectedClass, $token);
        $this->assertSame($expectedUserIdentifier, $token->getUserIdentifier());
    }

    public static function provideTokenChanges(): iterable
    {
        yield 'login that migrates the session' => [static function (Session $session, TokenStorageInterface $tokenStorage): void {
            $session->migrate(true);
            $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('bar', 'bar'), 'context_key', ['ROLE_USER']));
        }, UsernamePasswordToken::class, 'bar'];

        yield 'login that invalidates the session' => [static function (Session $session, TokenStorageInterface $tokenStorage): void {
            $session->invalidate();
            $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('bar', 'bar'), 'context_key', ['ROLE_USER']));
        }, UsernamePasswordToken::class, 'bar'];

        yield 'impersonation' => [static function (Session $session, TokenStorageInterface $tokenStorage): void {
            $tokenStorage->setToken(new SwitchUserToken(new InMemoryUser('bar', 'bar'), 'context_key', ['ROLE_USER'], $tokenStorage->getToken()));
        }, SwitchUserToken::class, 'bar'];

        yield 'exit of impersonation' => [static function (Session $session, TokenStorageInterface $tokenStorage): void {
            $tokenStorage->setToken($tokenStorage->getToken()->getOriginalToken());
        }, UsernamePasswordToken::class, 'admin'];
    }

    public function testTokenSetDuringTheRequestIsStoredInTheNewSessionOfAnExpiredSessionCookie()
    {
        $storage = new StrictModeMockArraySessionStorage();
        $storage->setId('expired');
        $storage->destroy();
        $session = new Session($storage);
        $request = new Request([], [], [], ['MOCKSESSID' => 'expired']);
        $request->setSession($session);

        $tokenStorage = new TokenStorage();
        $listener = new ContextListener($tokenStorage, [], 'context_key');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));
        $this->assertNull($tokenStorage->getToken());
        $sessionId = $session->getId();

        $tokenStorage->setToken(new RememberMeToken(new InMemoryUser('foo', 'bar'), 'context_key'));
        $session->save();
        $storage->destroy();
        $this->onKernelResponse($listener, $request);

        $this->assertNotSame($sessionId, $session->getId());
        $this->assertInstanceOf(RememberMeToken::class, unserialize($session->get('_security_context_key')));
    }

    public function testTokenSetDuringTheRequestIsStoredWithoutSessionCookie()
    {
        $session = new Session(new StrictModeMockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);

        $tokenStorage = new TokenStorage();
        $listener = new ContextListener($tokenStorage, [], 'context_key');
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('foo', 'bar'), 'context_key', ['ROLE_USER']));
        $this->onKernelResponse($listener, $request);

        $this->assertSame('foo', unserialize($session->get('_security_context_key'))->getUserIdentifier());
    }

    public function testTokenIsRemovedOnLogout()
    {
        [$listener, $request, $tokenStorage] = $this->authenticateFromSession(new StrictModeMockArraySessionStorage());
        $session = $request->getSession();

        $tokenStorage->setToken(null);
        $session->invalidate();
        $this->onKernelResponse($listener, $request);

        $this->assertFalse($session->has('_security_context_key'));
    }

    public function testTokenIsRemovedWhenTheUserChanged()
    {
        [$listener, $request, $tokenStorage] = $this->authenticateFromSession(new StrictModeMockArraySessionStorage(), null, ['foo' => ['password' => 'changed']]);
        $session = $request->getSession();
        $this->assertNull($tokenStorage->getToken());

        $session->save();
        $this->onKernelResponse($listener, $request);

        $this->assertFalse($session->has('_security_context_key'));
    }

    protected function runSessionOnKernelResponse($newToken, $original = null)
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->attributes->set('_security_firewall_run', '_security_session');
        $request->setSession($session);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        if (null !== $original) {
            $session->set('_security_session', $original);
        }

        $factories = ['request_stack' => static fn () => $requestStack];
        $tokenStorage = new UsageTrackingTokenStorage(new TokenStorage(), new class($factories) implements ContainerInterface {
            use ServiceLocatorTrait;
        });

        $tokenStorage->setToken($newToken);

        $request->cookies->set('MOCKSESSID', true);

        $sessionId = $session->getId();
        $usageIndex = $session->getUsageIndex();

        $event = new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response()
        );

        $listener = new ContextListener($tokenStorage, [], 'session', null, new EventDispatcher(), null, $tokenStorage->enableUsageTracking(...));
        $listener->onKernelResponse($event);

        if ($session->getId() === $sessionId) {
            $this->assertSame($usageIndex, $session->getUsageIndex());
        } else {
            $this->assertNotSame($usageIndex, $session->getUsageIndex());
        }

        return $session;
    }

    private function dispatchTokenDeauthenticatedEvent(array $userProviders): TokenDeauthenticatedEvent
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize(new UsernamePasswordToken(new InMemoryUser('foo', 'bar'), 'context_key', ['ROLE_USER'])));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $deauthenticatedEvent = null;
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(TokenDeauthenticatedEvent::class, static function (TokenDeauthenticatedEvent $event) use (&$deauthenticatedEvent): void {
            $deauthenticatedEvent = $event;
        });

        $listener = new ContextListener(new TokenStorage(), $userProviders, 'context_key', null, $dispatcher);
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        $this->assertInstanceOf(TokenDeauthenticatedEvent::class, $deauthenticatedEvent);

        return $deauthenticatedEvent;
    }

    /**
     * @param callable|callable[] $listeners
     *
     * @return array{0: TokenStorageInterface, 1: TokenDeauthenticatedEvent|null}
     */
    private function refreshUserWithListener(callable|array $listeners, ?InMemoryUser $refreshedUser = null, ?TokenInterface $token = null): array
    {
        $token ??= new UsernamePasswordToken(new InMemoryUser('foo', 'bar'), 'context_key', ['ROLE_USER']);

        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize($token));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);

        $userProvider = $this->createStub(UserProviderInterface::class);
        $userProvider->method('supportsClass')->willReturn(true);
        $userProvider->method('refreshUser')->willReturnCallback(static fn (UserInterface $user) => $refreshedUser ?? $user);

        $deauthenticatedEvent = null;
        $dispatcher = new EventDispatcher();

        foreach (\is_array($listeners) ? $listeners : [$listeners] as $listener) {
            $dispatcher->addListener(CheckRefreshedUserEvent::class, $listener);
        }

        $dispatcher->addListener(TokenDeauthenticatedEvent::class, static function (TokenDeauthenticatedEvent $event) use (&$deauthenticatedEvent): void {
            $deauthenticatedEvent = $event;
        });

        $tokenStorage = new TokenStorage();
        $contextListener = new ContextListener($tokenStorage, [$userProvider], 'context_key', null, $dispatcher);
        $contextListener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        return [$tokenStorage, $deauthenticatedEvent];
    }

    private function handleEventWithPreviousSession($userProviders, ?UserInterface $user = null)
    {
        $tokenUser = $user ?? new InMemoryUser('foo', 'bar');
        $session = new Session(new MockArraySessionStorage());
        $session->set('_security_context_key', serialize(new UsernamePasswordToken($tokenUser, 'context_key', ['ROLE_USER'])));

        $request = new Request();
        $request->setSession($session);
        $request->cookies->set('MOCKSESSID', true);
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $tokenStorage = new TokenStorage();
        $usageIndex = $session->getUsageIndex();

        $factories = ['request_stack' => static fn () => $requestStack];
        $tokenStorage = new UsageTrackingTokenStorage($tokenStorage, new class($factories) implements ContainerInterface {
            use ServiceLocatorTrait;
        });
        $sessionTrackerEnabler = $tokenStorage->enableUsageTracking(...);

        $listener = new ContextListener($tokenStorage, $userProviders, 'context_key', null, null, null, $sessionTrackerEnabler);

        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        if (null !== $user) {
            ++$usageIndex;
        }

        $this->assertSame($usageIndex, $session->getUsageIndex());
        $tokenStorage->getToken();
        $this->assertSame(1 + $usageIndex, $session->getUsageIndex());

        return $tokenStorage;
    }

    private function authenticateFromSession(StrictModeMockArraySessionStorage $storage, ?TokenInterface $token = null, array $users = ['foo' => ['password' => 'bar'], 'admin' => ['password' => 'bar']])
    {
        $session = new Session($storage);
        $session->set('_security_context_key', serialize($token ?? new UsernamePasswordToken(new InMemoryUser('foo', 'bar'), 'context_key', ['ROLE_USER'])));
        $session->save();

        $request = new Request([], [], [], ['MOCKSESSID' => $session->getId()]);
        $request->setSession($session);

        $tokenStorage = new TokenStorage();
        $listener = new ContextListener($tokenStorage, [new InMemoryUserProvider($users)], 'context_key', null, null, null, static function (): void {});
        $listener->authenticate(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        return [$listener, $request, $tokenStorage];
    }

    private function onKernelResponse(ContextListener $listener, Request $request)
    {
        $listener->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
    }
}

/**
 * Starts a session destroyed by another request under a new id, as PHP does in strict mode.
 */
class StrictModeMockArraySessionStorage extends MockArraySessionStorage
{
    private $destroyed = false;

    public function destroy(): void
    {
        $this->destroyed = true;
    }

    public function start(): bool
    {
        if (!$this->started && $this->destroyed) {
            $this->destroyed = false;
            $this->id = $this->generateId();
            $this->data = [];
        }

        return parent::start();
    }
}

class NotSupportingUserProvider implements UserProviderInterface
{
    private bool $throwsUnsupportedException;

    public function __construct($throwsUnsupportedException)
    {
        $this->throwsUnsupportedException = $throwsUnsupportedException;
    }

    public function loadUserByUsername($username): UserInterface
    {
        throw new UserNotFoundException();
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        throw new UserNotFoundException();
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if ($this->throwsUnsupportedException) {
            throw new UnsupportedUserException();
        }

        return $user;
    }

    public function supportsClass($class): bool
    {
        return false;
    }
}

class SupportingUserProvider implements UserProviderInterface
{
    private ?InMemoryUser $refreshedUser;

    public function __construct(?InMemoryUser $refreshedUser = null)
    {
        $this->refreshedUser = $refreshedUser;
    }

    public function loadUserByUsername($username): UserInterface
    {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof InMemoryUser) {
            throw new UnsupportedUserException();
        }

        if (null === $this->refreshedUser) {
            throw new UserNotFoundException();
        }

        return $this->refreshedUser;
    }

    public function supportsClass($class): bool
    {
        return InMemoryUser::class === $class;
    }
}

class RefreshTrackingUserProvider extends InMemoryUserProvider
{
    public array $refreshedIdentifiers = [];

    public function refreshUser(UserInterface $user): UserInterface
    {
        $this->refreshedIdentifiers[] = $user->getUserIdentifier();

        return parent::refreshUser($user);
    }
}

class CustomToken implements TokenInterface
{
    private UserInterface $user;
    private array $roles;

    public function __construct(UserInterface $user, array $roles)
    {
        $this->user = $user;
        $this->roles = $roles;
    }

    public function __serialize(): array
    {
        return [$this->user, $this->roles];
    }

    public function __unserialize(array $data): void
    {
        [$this->user, $this->roles] = $data;
    }

    public function __toString(): string
    {
        return $this->user->getUserIdentifier();
    }

    public function getRoleNames(): array
    {
        return $this->roles;
    }

    public function getUser(): UserInterface
    {
        return $this->user;
    }

    public function setUser($user): void
    {
        $this->user = $user;
    }

    public function getUserIdentifier(): string
    {
        return $this->getUserIdentifier();
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }

    public function getAttributes(): array
    {
        return [];
    }

    public function setAttributes(array $attributes): void
    {
    }

    public function hasAttribute(string $name): bool
    {
        return false;
    }

    public function getAttribute(string $name): mixed
    {
        return null;
    }

    public function setAttribute(string $name, $value): void
    {
    }
}
