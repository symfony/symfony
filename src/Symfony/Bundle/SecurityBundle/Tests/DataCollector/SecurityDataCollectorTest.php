<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\DataCollector;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\DataCollector\SecurityDataCollector;
use Symfony\Bundle\SecurityBundle\Debug\TraceableFirewallListener;
use Symfony\Bundle\SecurityBundle\DependencyInjection\MainConfiguration;
use Symfony\Bundle\SecurityBundle\EventListener\VoteListener;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\AuthenticationTrustResolver;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\TraceableAccessDecisionManager;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Core\Authorization\Voter\CallableVoter;
use Symfony\Component\Security\Core\Authorization\Voter\RoleVoter;
use Symfony\Component\Security\Core\Authorization\Voter\TraceableVoter;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Dumper\MermaidDumper;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\InMemoryUserProvider;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;
use Symfony\Component\Security\Http\Firewall\AbstractListener;
use Symfony\Component\Security\Http\Impersonate\ImpersonateUrlGenerator;
use Symfony\Component\Security\Http\Logout\LogoutUrlGenerator;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class SecurityDataCollectorTest extends TestCase
{
    public function testCollectDeauthentication()
    {
        $token = new UsernamePasswordToken(new InMemoryUser('jane', 'password'), 'main', ['ROLE_USER']);
        $event = new TokenDeauthenticatedEvent($token, new Request(), 'the user has changed', [InMemoryUserProvider::class]);

        $collector = new SecurityDataCollector(new TokenStorage());
        $collector->collectDeauthentication($event);
        $collector->collect(new Request(), new Response());

        $this->assertSame([
            'reason' => 'the user has changed',
            'providers' => [InMemoryUserProvider::class],
            'user' => 'jane',
        ], $collector->getDeauthentication());
    }

    public function testDeauthenticationReachesEveryProfileOfTheRequest()
    {
        $token = new UsernamePasswordToken(new InMemoryUser('jane', 'password'), 'main', ['ROLE_USER']);

        $collector = new SecurityDataCollector(new TokenStorage());
        $collector->collectDeauthentication(new TokenDeauthenticatedEvent($token, new Request()));

        // a sub-request finishes before the main one, so it collects first
        $collector->collect(new Request(), new Response());
        $this->assertNotNull($collector->getDeauthentication());

        $collector->collect(new Request(), new Response());
        $this->assertNotNull($collector->getDeauthentication());
    }

    public function testResetClearsDeauthentication()
    {
        $token = new UsernamePasswordToken(new InMemoryUser('jane', 'password'), 'main', ['ROLE_USER']);

        $collector = new SecurityDataCollector(new TokenStorage());
        $collector->collectDeauthentication(new TokenDeauthenticatedEvent($token, new Request()));
        $collector->reset();
        $collector->collect(new Request(), new Response());

        $this->assertNull($collector->getDeauthentication());
    }

    public function testGetDeauthenticationAfterLateCollect()
    {
        $token = new UsernamePasswordToken(new InMemoryUser('jane', 'password'), 'main', ['ROLE_USER']);

        $collector = new SecurityDataCollector(new TokenStorage());
        $collector->collectDeauthentication(new TokenDeauthenticatedEvent($token, new Request(), 'the user could not be found by any user provider', [InMemoryUserProvider::class]));
        $collector->collect(new Request(), new Response());
        $collector->lateCollect();

        $deauthentication = $collector->getDeauthentication();

        $this->assertInstanceOf(Data::class, $deauthentication);
        $this->assertSame([
            'reason' => 'the user could not be found by any user provider',
            'providers' => [InMemoryUserProvider::class],
            'user' => 'jane',
        ], $deauthentication->getValue(true));
    }

    public function testCollectWhenSecurityIsDisabled()
    {
        $collector = new SecurityDataCollector(null, null, null, null, null, null);
        $collector->collect(new Request(), new Response());

        $this->assertSame('security', $collector->getName());
        $this->assertFalse($collector->isEnabled());
        $this->assertFalse($collector->isAuthenticated());
        $this->assertFalse($collector->isImpersonated());
        $this->assertNull($collector->getImpersonatorUser());
        $this->assertNull($collector->getImpersonationExitPath());
        $this->assertNull($collector->getTokenClass());
        $this->assertFalse($collector->supportsRoleHierarchy());
        $this->assertCount(0, $collector->getRoles());
        $this->assertCount(0, $collector->getInheritedRoles());
        $this->assertSame('', $collector->getUser());
        $this->assertNull($collector->getFirewall());
    }

    public function testCollectWhenAuthenticationTokenIsNull()
    {
        $tokenStorage = new TokenStorage();
        $mermaidDumper = $this->createMock(MermaidDumper::class);

        $mermaidDumper
            ->expects($this->once())
            ->method('dump')
            ->with($this->getRoleHierarchy())
            ->willReturn('graph TD; A-->B;');

        $collector = new SecurityDataCollector($tokenStorage, $this->getRoleHierarchy(), mermaidDumper: $mermaidDumper);
        $collector->collect(new Request(), new Response());
        $collector->lateCollect();

        $this->assertTrue($collector->isEnabled());
        $this->assertFalse($collector->isAuthenticated());
        $this->assertFalse($collector->isImpersonated());
        $this->assertNull($collector->getImpersonatorUser());
        $this->assertNull($collector->getImpersonationExitPath());
        $this->assertNull($collector->getTokenClass());
        $this->assertTrue($collector->supportsRoleHierarchy());
        $this->assertCount(0, $collector->getRoles());
        $this->assertCount(0, $collector->getInheritedRoles());
        $this->assertSame('', $collector->getUser());
        $this->assertNull($collector->getFirewall());
    }

    public function testCollectDoesNotTriggerLazyFirewallOnStatelessRequest()
    {
        $cases = [
            'stateless request, lazy firewall not triggered' => [true, false, true, false, false],
            'stateless request, firewall already run' => [true, false, true, true, true],
            'stateless request, stateless firewall' => [true, true, true, false, true],
            'stateless request, security disabled' => [true, false, false, false, true],
            'stateful request, lazy firewall not triggered' => [false, false, true, false, true],
        ];

        foreach ($cases as $case => [$stateless, $statelessFirewall, $securityEnabled, $firewallRun, $expectedInitialized]) {
            $initialized = false;
            $tokenStorage = new TokenStorage();
            $tokenStorage->setInitializer(static function () use (&$initialized) {
                $initialized = true;
            });

            $request = new Request();
            $request->attributes->set('_stateless', $stateless);
            if ($firewallRun) {
                $request->attributes->set('_security_firewall_run', '_security_main');
            }

            $firewallMap = $this->createStub(FirewallMap::class);
            $firewallMap->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'security.user_checker.main', null, $securityEnabled, $statelessFirewall));

            $collector = new SecurityDataCollector($tokenStorage, null, null, null, $firewallMap, null);
            $collector->collect($request, new Response());

            $this->assertTrue($collector->isEnabled(), $case);
            $this->assertFalse($collector->isAuthenticated(), $case);
            $this->assertSame($expectedInitialized, $initialized, $case);
        }
    }

    #[DataProvider('provideRoles')]
    public function testCollectAuthenticationTokenAndRoles(array $roles, array $normalizedRoles, array $inheritedRoles)
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('hhamon', 'P4$$w0rD', $roles), 'provider', $roles));
        $mermaidDumper = $this->createMock(MermaidDumper::class);

        $mermaidDumper
            ->expects($this->once())
            ->method('dump')
            ->with($this->getRoleHierarchy())
            ->willReturn('graph TD; A-->B;');

        $collector = new SecurityDataCollector($tokenStorage, $this->getRoleHierarchy(), mermaidDumper: $mermaidDumper);
        $collector->collect(new Request(), new Response());
        $collector->lateCollect();

        $this->assertTrue($collector->isEnabled());
        $this->assertTrue($collector->isAuthenticated());
        $this->assertFalse($collector->isImpersonated());
        $this->assertNull($collector->getImpersonatorUser());
        $this->assertNull($collector->getImpersonationExitPath());
        $this->assertSame(UsernamePasswordToken::class, $collector->getTokenClass()->getValue());
        $this->assertTrue($collector->supportsRoleHierarchy());
        $this->assertSame($normalizedRoles, $collector->getRoles()->getValue(true));
        $this->assertSame($inheritedRoles, $collector->getInheritedRoles()->getValue(true));
        $this->assertSame('hhamon', $collector->getUser());
    }

    public function testCollectSwitchUserToken()
    {
        $adminToken = new UsernamePasswordToken(new InMemoryUser('yceruto', 'P4$$w0rD', ['ROLE_ADMIN']), 'provider', ['ROLE_ADMIN']);

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new SwitchUserToken(new InMemoryUser('hhamon', 'P4$$w0rD', ['ROLE_USER']), 'provider', ['ROLE_USER'], $adminToken));
        $mermaidDumper = $this->createMock(MermaidDumper::class);

        $mermaidDumper
            ->expects($this->once())
            ->method('dump')
            ->with($this->getRoleHierarchy())
            ->willReturn('graph TD; A-->B;');

        $collector = new SecurityDataCollector($tokenStorage, $this->getRoleHierarchy(), mermaidDumper: $mermaidDumper);
        $collector->collect(new Request(), new Response());
        $collector->lateCollect();

        $this->assertTrue($collector->isEnabled());
        $this->assertTrue($collector->isAuthenticated());
        $this->assertTrue($collector->isImpersonated());
        $this->assertSame('yceruto', $collector->getImpersonatorUser());
        $this->assertSame(SwitchUserToken::class, $collector->getTokenClass()->getValue());
        $this->assertTrue($collector->supportsRoleHierarchy());
        $this->assertSame(['ROLE_USER'], $collector->getRoles()->getValue(true));
        $this->assertSame([], $collector->getInheritedRoles()->getValue(true));
        $this->assertSame('hhamon', $collector->getUser());
    }

    public function testCollectImpersonationExitPathFromTheUrlGenerator()
    {
        $adminToken = new UsernamePasswordToken(new InMemoryUser('yceruto', 'P4$$w0rD', ['ROLE_ADMIN']), 'provider', ['ROLE_ADMIN']);

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new SwitchUserToken(new InMemoryUser('hhamon', 'P4$$w0rD', ['ROLE_USER']), 'provider', ['ROLE_USER'], $adminToken));

        $switchUser = [
            'parameter' => '_switch_user',
            'path' => '/switch-user',
            'enable_csrf' => true,
            'csrf_parameter' => '_csrf_token',
            'csrf_token_id' => 'switch_user',
        ];

        $firewallMap = $this->createStub(FirewallMap::class);
        $firewallMap->method('getFirewallConfig')->willReturn(new FirewallConfig('dummy', 'security.user_checker.dummy', switchUser: $switchUser));

        $request = Request::create('/profile');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $csrfTokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('getToken')->willReturn(new CsrfToken('switch_user', 'T0K3N'));

        $impersonateUrlGenerator = new ImpersonateUrlGenerator($requestStack, $firewallMap, $tokenStorage, null, $csrfTokenManager);

        $collector = new SecurityDataCollector($tokenStorage, null, null, null, $firewallMap, null, $impersonateUrlGenerator);
        $collector->collect($request, new Response());

        $this->assertSame('/switch-user?_switch_user=_exit&_csrf_token=T0K3N&_target_path=%2Fprofile', $collector->getImpersonationExitPath());
    }

    #[DataProvider('provideLogoutRouteMethods')]
    public function testCollectLogoutFormOnlyWhenTheLogoutRouteRejectsGet(string $logoutPath, array $methods, bool $expectsForm)
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setMethods($methods));
        $context = (new RequestContext())->setMethod('POST');

        [$collector, $request] = $this->createLogoutCollector($logoutPath, $routes, $context);
        $collector->collect($request, new Response());

        $this->assertSame('/logout?_csrf_token=T0K3N', $collector->getLogoutUrl());
        $this->assertSame($expectsForm ? ['action' => '/logout', 'fields' => ['_csrf_token' => 'T0K3N'], 'csrf_field' => '_csrf_token', 'csrf_field_attr' => ['data-controller' => 'csrf-protection']] : null, $collector->getLogoutForm());
        $this->assertSame('POST', $context->getMethod());

        $collector->lateCollect();
        $collector = unserialize(serialize($collector));

        if ($expectsForm) {
            $this->assertSame(['action' => '/logout', 'fields' => ['_csrf_token' => 'T0K3N'], 'csrf_field' => '_csrf_token', 'csrf_field_attr' => ['data-controller' => 'csrf-protection']], $collector->getLogoutForm());
        } else {
            $this->assertNull($collector->getLogoutForm());
        }
    }

    public static function provideLogoutRouteMethods(): iterable
    {
        foreach (['route name' => 'app_logout', 'path' => '/logout'] as $type => $logoutPath) {
            yield "GET only, $type" => [$logoutPath, ['GET'], false];
            yield "POST only, $type" => [$logoutPath, ['POST'], true];
            yield "any method, $type" => [$logoutPath, [], false];
            yield "GET and POST, $type" => [$logoutPath, ['GET', 'POST'], false];
            yield "POST and DELETE, $type" => [$logoutPath, ['POST', 'DELETE'], true];
            yield "DELETE only, $type" => [$logoutPath, ['DELETE'], false];
            yield "HEAD only, $type" => [$logoutPath, ['HEAD'], false];
        }
    }

    public function testCollectLogoutFormStripsTheBaseUrl()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setMethods(['POST']));
        $context = new RequestContext('/index.php');

        [$collector, $request] = $this->createLogoutCollector('app_logout', $routes, $context);
        $collector->collect($request, new Response());

        $this->assertSame('/index.php/logout', $collector->getLogoutForm()['action']);
    }

    public function testCollectNoLogoutFormWithoutUrlMatcher()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setMethods(['POST']));

        [$collector, $request] = $this->createLogoutCollector('app_logout', $routes, new RequestContext(), false);
        $collector->collect($request, new Response());

        $this->assertSame('/logout?_csrf_token=T0K3N', $collector->getLogoutUrl());
        $this->assertNull($collector->getLogoutForm());
    }

    public function testCollectNoLogoutFormWhenNoRouteMatchesTheLogoutPath()
    {
        [$collector, $request] = $this->createLogoutCollector('/logout', new RouteCollection(), new RequestContext());
        $collector->collect($request, new Response());

        $this->assertSame('/logout?_csrf_token=T0K3N', $collector->getLogoutUrl());
        $this->assertNull($collector->getLogoutForm());
    }

    public function testCollectLogoutFormWhenOnlyAPostRequestMatchesTheConditionOfTheLogoutRoute()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setCondition("request.isMethod('POST')"));

        [$collector, $request] = $this->createLogoutCollector('app_logout', $routes, new RequestContext());
        $collector->collect($request, new Response());

        $this->assertSame('/logout', $collector->getLogoutForm()['action']);
    }

    public function testCollectNoLogoutFormWhenTheGetOnlyLogoutRouteIsOnAnotherHost()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setHost('auth.example.com')->setMethods(['GET']));
        $routes->add('app_other', (new Route('/logout'))->setHost('app.example.com')->setMethods(['POST']));

        [$collector, $request] = $this->createLogoutCollector('app_logout', $routes, (new RequestContext())->setHost('app.example.com'));
        $collector->collect($request, new Response());

        $this->assertSame('//auth.example.com/logout?_csrf_token=T0K3N', $collector->getLogoutUrl());
        $this->assertNull($collector->getLogoutForm());
    }

    public function testCollectLogoutFormWhenThePostOnlyLogoutRouteIsOnAnotherHost()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setHost('auth.example.com')->setMethods(['POST']));
        $routes->add('app_other', (new Route('/logout'))->setHost('app.example.com')->setMethods(['GET']));

        [$collector, $request] = $this->createLogoutCollector('app_logout', $routes, (new RequestContext())->setHost('app.example.com'));
        $collector->collect($request, new Response());

        $this->assertSame('//auth.example.com/logout', $collector->getLogoutForm()['action']);
    }

    public function testCollectLogoutFormWhenThePostOnlyLogoutRouteRequiresAnotherScheme()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setSchemes(['https'])->setMethods(['POST']));

        [$collector, $request] = $this->createLogoutCollector('app_logout', $routes, (new RequestContext())->setHost('app.example.com'));
        $collector->collect($request, new Response());

        $this->assertSame('https://app.example.com/logout', $collector->getLogoutForm()['action']);
    }

    public function testCollectNoLogoutFormWhenTheLogoutPathIsNotUnderTheBaseUrl()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setMethods(['POST']));
        $context = new RequestContext('/app');

        [$collector, $request] = $this->createLogoutCollector('/abc/logout', $routes, $context);
        $collector->collect($request, new Response());

        $this->assertSame('/abc/logout?_csrf_token=T0K3N', $collector->getLogoutUrl());
        $this->assertNull($collector->getLogoutForm());
    }

    public function testCollectLogoutFormWithCustomCsrfFieldAttributes()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setMethods(['POST']));

        [$collector, $request] = $this->createLogoutCollector('app_logout', $routes, new RequestContext(), true, ['data-csrf' => 'on']);
        $collector->collect($request, new Response());

        $this->assertSame(['data-csrf' => 'on'], $collector->getLogoutForm()['csrf_field_attr']);
    }

    public function testCollectLogoutFormWithoutCsrfProtection()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setMethods(['POST']));

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('hhamon', 'P4$$w0rD', ['ROLE_USER']), 'main', ['ROLE_USER']));
        $context = new RequestContext();
        $logoutUrlGenerator = new LogoutUrlGenerator(null, new UrlGenerator($routes, $context), $tokenStorage);
        $logoutUrlGenerator->registerListener('main', 'app_logout', null, null);

        $collector = new SecurityDataCollector($tokenStorage, null, $logoutUrlGenerator, null, null, null, null, new MermaidDumper(), new UrlMatcher($routes, $context), ['data-controller' => 'csrf-protection']);
        $collector->collect(new Request(), new Response());

        $this->assertSame(['action' => '/logout', 'fields' => [], 'csrf_field' => null, 'csrf_field_attr' => []], $collector->getLogoutForm());
    }

    public function testCollectRestoresTheRequestContextWhenTheUrlMatcherFails()
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setMethods(['POST']));
        $context = new RequestContext();

        $calls = [];
        $urlMatcher = $this->createMock(UrlMatcherInterface::class);
        $urlMatcher->method('getContext')->willReturn($context);
        $urlMatcher->expects($this->exactly(2))->method('setContext')->willReturnCallback(static function (RequestContext $c) use ($context, &$calls) {
            $calls[] = $c === $context ? 'original' : $c->getMethod().' '.$c->getPathInfo();
        });
        $urlMatcher->method('match')->willThrowException(new \RuntimeException('Condition failed.'));

        [$collector, $request] = $this->createLogoutCollector('app_logout', $routes, $context, true, ['data-controller' => 'csrf-protection'], $urlMatcher);
        $collector->collect($request, new Response());

        $this->assertSame(['GET /logout', 'original'], $calls);
        $this->assertSame('/logout?_csrf_token=T0K3N', $collector->getLogoutUrl());
        $this->assertNull($collector->getLogoutForm());
    }

    public function testGetLogoutFormFromAProfileWithoutIt()
    {
        $collector = new SecurityDataCollector();
        $collector->__unserialize(['data' => []]);

        $this->assertNull($collector->getLogoutForm());
        $this->assertNull($collector->getImpersonationExitForm());
    }

    #[DataProvider('provideImpersonationExitRouteMethods')]
    public function testCollectImpersonationExitFormOnlyWhenTheSwitchUserRouteRejectsGet(array $methods, bool $expectsForm)
    {
        $adminToken = new UsernamePasswordToken(new InMemoryUser('yceruto', 'P4$$w0rD', ['ROLE_ADMIN']), 'provider', ['ROLE_ADMIN']);

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new SwitchUserToken(new InMemoryUser('hhamon', 'P4$$w0rD', ['ROLE_USER']), 'provider', ['ROLE_USER'], $adminToken));

        $switchUser = [
            'parameter' => '_switch_user',
            'path' => 'app_switch_user',
            'enable_csrf' => true,
            'csrf_parameter' => '_csrf_token',
            'csrf_token_id' => 'switch_user',
        ];

        $firewallMap = $this->createStub(FirewallMap::class);
        $firewallMap->method('getFirewallConfig')->willReturn(new FirewallConfig('dummy', 'security.user_checker.dummy', null, true, false, null, null, null, null, null, [], $switchUser));

        $request = Request::create('/profile');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $csrfTokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('getToken')->willReturn(new CsrfToken('switch_user', 'T0K3N'));

        $routes = new RouteCollection();
        $routes->add('app_switch_user', (new Route('/switch-user'))->setMethods($methods));
        $context = new RequestContext();

        $impersonateUrlGenerator = new ImpersonateUrlGenerator($requestStack, $firewallMap, $tokenStorage, new UrlGenerator($routes, $context), $csrfTokenManager);

        $collector = new SecurityDataCollector($tokenStorage, null, null, null, $firewallMap, null, $impersonateUrlGenerator, new MermaidDumper(), new UrlMatcher($routes, $context), ['data-controller' => 'csrf-protection']);
        $collector->collect($request, new Response());

        $this->assertSame('/switch-user?_switch_user=_exit&_csrf_token=T0K3N&_target_path=%2Fprofile', $collector->getImpersonationExitPath());
        $this->assertSame($expectsForm ? ['action' => '/switch-user', 'fields' => ['_switch_user' => '_exit', '_csrf_token' => 'T0K3N', '_target_path' => '/profile'], 'csrf_field' => '_csrf_token', 'csrf_field_attr' => ['data-controller' => 'csrf-protection']] : null, $collector->getImpersonationExitForm());
    }

    public static function provideImpersonationExitRouteMethods(): iterable
    {
        yield 'GET only' => [['GET'], false];
        yield 'POST only' => [['POST'], true];
        yield 'any method' => [[], false];
        yield 'GET and POST' => [['GET', 'POST'], false];
        yield 'DELETE only' => [['DELETE'], false];
    }

    public function testGetFirewall()
    {
        $firewallConfig = new FirewallConfig('dummy', 'security.request_matcher.dummy', 'security.user_checker.dummy');
        $request = new Request();

        $firewallMap = $this
            ->getMockBuilder(FirewallMap::class)
            ->disableOriginalConstructor()
            ->getMock();
        $firewallMap
            ->expects($this->once())
            ->method('getFirewallConfig')
            ->with($request)
            ->willReturn($firewallConfig);

        $collector = new SecurityDataCollector(null, null, null, null, $firewallMap, new TraceableFirewallListener($firewallMap, new LogoutUrlGenerator()));
        $collector->collect($request, new Response());
        $collector->lateCollect();
        $collected = $collector->getFirewall();

        $this->assertSame($firewallConfig->getName(), $collected['name']);
        $this->assertSame($firewallConfig->getRequestMatcher(), $collected['request_matcher']);
        $this->assertSame($firewallConfig->isSecurityEnabled(), $collected['security_enabled']);
        $this->assertSame($firewallConfig->isStateless(), $collected['stateless']);
        $this->assertSame($firewallConfig->getProvider(), $collected['provider']);
        $this->assertSame($firewallConfig->getContext(), $collected['context']);
        $this->assertSame($firewallConfig->getEntryPoint(), $collected['entry_point']);
        $this->assertSame($firewallConfig->getAccessDeniedHandler(), $collected['access_denied_handler']);
        $this->assertSame($firewallConfig->getAccessDeniedUrl(), $collected['access_denied_url']);
        $this->assertSame($firewallConfig->getUserChecker(), $collected['user_checker']);
        $this->assertSame($firewallConfig->getAuthenticators(), $collected['authenticators']->getValue());
    }

    public function testGetFirewallReturnsNull()
    {
        $request = new Request();
        $response = new Response();

        // Don't inject any firewall map
        $collector = new SecurityDataCollector(null, null, null, null, null, null);
        $collector->collect($request, $response);
        $this->assertNull($collector->getFirewall());

        // Inject an instance that is not context aware
        $firewallMap = new FirewallMap(new Container(), []);

        $collector = new SecurityDataCollector(null, null, null, null, $firewallMap, new TraceableFirewallListener($firewallMap, new LogoutUrlGenerator()));
        $collector->collect($request, $response);
        $this->assertNull($collector->getFirewall());

        // Null config
        $firewallMap = new FirewallMap(new Container(), []);

        $collector = new SecurityDataCollector(null, null, null, null, $firewallMap, new TraceableFirewallListener($firewallMap, new LogoutUrlGenerator()));
        $collector->collect($request, $response);
        $this->assertNull($collector->getFirewall());
    }

    #[Group('time-sensitive')]
    public function testGetListeners()
    {
        $request = new Request();
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
        $event->setResponse($response = new Response());
        $listener = new class extends AbstractListener {
            public int $callCount = 0;

            public function supports(Request $request): ?bool
            {
                return true;
            }

            public function authenticate(RequestEvent $event): void
            {
                ++$this->callCount;
            }
        };
        $firewallMap = $this
            ->getMockBuilder(FirewallMap::class)
            ->disableOriginalConstructor()
            ->getMock();
        $firewallMap
            ->method('getFirewallConfig')
            ->willReturnMap([
                [$request, null],
            ]);
        $firewallMap
            ->expects($this->once())
            ->method('getListeners')
            ->with($request)
            ->willReturn([[$listener], null, null]);

        $firewall = new TraceableFirewallListener($firewallMap, new LogoutUrlGenerator());
        $firewall->onKernelRequest($event);

        $collector = new SecurityDataCollector(null, null, null, null, $firewallMap, $firewall);
        $collector->collect($request, $response);

        $this->assertCount(1, $collector->getListeners());
        $collector->lateCollect();
        $this->assertSame(1, $listener->callCount);
    }

    public function testCollectShowsTheNameOfStringableVoters()
    {
        $isAuthor = new CallableVoter(static fn () => true, [], ['view'], null, 'App\PostRules::isAuthor');
        $isPublic = new CallableVoter(static fn () => null, [], ['view'], null, 'App\PostRules::isPublic');

        $decoratedAccessDecisionManager = $this->createStub(AccessDecisionManagerInterface::class);
        $accessDecisionManager = new TraceableAccessDecisionManager($decoratedAccessDecisionManager);
        $decoratedAccessDecisionManager->method('decide')->willReturnCallback(static function (TokenInterface $token, array $attributes) use ($accessDecisionManager, $isAuthor, $isPublic) {
            $accessDecisionManager->addVoterVote($isAuthor, $attributes, VoterInterface::ACCESS_GRANTED);
            $accessDecisionManager->addVoterVote($isPublic, $attributes, VoterInterface::ACCESS_ABSTAIN);

            return true;
        });
        $accessDecisionManager->decide(new NullToken(), ['view'], new \stdClass());

        $dataCollector = new SecurityDataCollector(null, null, null, $accessDecisionManager, null, null);

        $dataCollector->collect(new Request(), new Response());
        $dataCollector->lateCollect();

        $this->assertSame(['App\PostRules::isAuthor', 'App\PostRules::isPublic'], $dataCollector->getVoters()->getValue(true));
        $this->assertSame(['App\PostRules::isAuthor', 'App\PostRules::isPublic'], array_column($dataCollector->getAccessDecisionLog()->getValue(true)[0]['voter_details'], 'class'));
    }

    public function testCollectCollectsDecisionLogWhenStrategyIsAffirmative()
    {
        $voter1 = new DummyVoter();
        $voter2 = new DummyVoter();

        $decoratedVoter1 = new TraceableVoter($voter1, new class implements EventDispatcherInterface {
            public function dispatch(object $event, ?string $eventName = null): object
            {
                return new \stdClass();
            }
        });

        $strategy = MainConfiguration::STRATEGY_AFFIRMATIVE;

        $accessDecisionManager = $this->createStub(TraceableAccessDecisionManager::class);

        $accessDecisionManager
            ->method('getStrategy')
            ->willReturn($strategy);

        $accessDecisionManager
            ->method('getVoters')
            ->willReturn([
                $decoratedVoter1,
                $decoratedVoter1,
            ]);

        $accessDecisionManager
            ->method('getDecisionLog')
            ->willReturn([[
                'attributes' => ['view'],
                'object' => new \stdClass(),
                'result' => true,
                'voterDetails' => [
                    ['voter' => $voter1, 'attributes' => ['view'], 'vote' => VoterInterface::ACCESS_ABSTAIN],
                    ['voter' => $voter2, 'attributes' => ['view'], 'vote' => VoterInterface::ACCESS_ABSTAIN],
                ],
            ]]);

        $dataCollector = new SecurityDataCollector(null, null, null, $accessDecisionManager, null, null);

        $dataCollector->collect(new Request(), new Response());
        $dataCollector->lateCollect();

        $actualDecisionLog = $dataCollector->getAccessDecisionLog()->getValue(true);

        $expectedDecisionLog = [[
            'attributes' => ['view'],
            'object' => [],
            'result' => true,
            'voter_details' => [
                ['class' => $voter1::class, 'attributes' => ['view'], 'vote' => VoterInterface::ACCESS_ABSTAIN, 'reasons' => []],
                ['class' => $voter2::class, 'attributes' => ['view'], 'vote' => VoterInterface::ACCESS_ABSTAIN, 'reasons' => []],
            ],
        ]];

        $this->assertEquals($actualDecisionLog, $expectedDecisionLog, 'Wrong value returned by getAccessDecisionLog');

        $actualVoterClasses = $dataCollector->getVoters()->getValue(true);

        $expectedVoterClasses = [
            $voter1::class,
            $voter2::class,
        ];

        $this->assertSame(
            $actualVoterClasses,
            $expectedVoterClasses,
            'Wrong value returned by getVoters'
        );

        $this->assertSame($dataCollector->getVoterStrategy(), $strategy, 'Wrong value returned by getVoterStrategy');
    }

    public function testCollectCollectsDecisionLogWhenStrategyIsUnanimous()
    {
        $voter1 = new DummyVoter();
        $voter2 = new DummyVoter();

        $decoratedVoter1 = new TraceableVoter($voter1, new class implements EventDispatcherInterface {
            public function dispatch(object $event, ?string $eventName = null): object
            {
                return new \stdClass();
            }
        });

        $strategy = MainConfiguration::STRATEGY_UNANIMOUS;

        $accessDecisionManager = $this->createStub(TraceableAccessDecisionManager::class);

        $accessDecisionManager
            ->method('getStrategy')
            ->willReturn($strategy);

        $accessDecisionManager
            ->method('getVoters')
            ->willReturn([
                $decoratedVoter1,
                $decoratedVoter1,
            ]);

        $accessDecisionManager
            ->method('getDecisionLog')
            ->willReturn([
                [
                    'attributes' => ['view', 'edit'],
                    'object' => new \stdClass(),
                    'result' => false,
                    'voterDetails' => [
                        ['voter' => $voter1, 'attributes' => ['view'], 'vote' => VoterInterface::ACCESS_DENIED],
                        ['voter' => $voter1, 'attributes' => ['edit'], 'vote' => VoterInterface::ACCESS_DENIED],
                        ['voter' => $voter2, 'attributes' => ['view'], 'vote' => VoterInterface::ACCESS_GRANTED],
                        ['voter' => $voter2, 'attributes' => ['edit'], 'vote' => VoterInterface::ACCESS_GRANTED],
                    ],
                ],
                [
                    'attributes' => ['update'],
                    'object' => new \stdClass(),
                    'result' => true,
                    'voterDetails' => [
                        ['voter' => $voter1, 'attributes' => ['update'], 'vote' => VoterInterface::ACCESS_GRANTED],
                        ['voter' => $voter2, 'attributes' => ['update'], 'vote' => VoterInterface::ACCESS_GRANTED],
                    ],
                ],
            ]);

        $dataCollector = new SecurityDataCollector(null, null, null, $accessDecisionManager, null, null);

        $dataCollector->collect(new Request(), new Response());
        $dataCollector->lateCollect();

        $actualDecisionLog = $dataCollector->getAccessDecisionLog()->getValue(true);

        $expectedDecisionLog = [
            [
                'attributes' => ['view', 'edit'],
                'object' => [],
                'result' => false,
                'voter_details' => [
                    ['class' => $voter1::class, 'attributes' => ['view'], 'vote' => VoterInterface::ACCESS_DENIED, 'reasons' => []],
                    ['class' => $voter1::class, 'attributes' => ['edit'], 'vote' => VoterInterface::ACCESS_DENIED, 'reasons' => []],
                    ['class' => $voter2::class, 'attributes' => ['view'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                    ['class' => $voter2::class, 'attributes' => ['edit'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                ],
            ],
            [
                'attributes' => ['update'],
                'object' => [],
                'result' => true,
                'voter_details' => [
                    ['class' => $voter1::class, 'attributes' => ['update'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                    ['class' => $voter2::class, 'attributes' => ['update'], 'vote' => VoterInterface::ACCESS_GRANTED, 'reasons' => []],
                ],
            ],
        ];

        $this->assertEquals($actualDecisionLog, $expectedDecisionLog, 'Wrong value returned by getAccessDecisionLog');

        $actualVoterClasses = $dataCollector->getVoters()->getValue(true);

        $expectedVoterClasses = [
            $voter1::class,
            $voter2::class,
        ];

        $this->assertSame(
            $actualVoterClasses,
            $expectedVoterClasses,
            'Wrong value returned by getVoters'
        );

        $this->assertSame($dataCollector->getVoterStrategy(), $strategy, 'Wrong value returned by getVoterStrategy');
    }

    public function testGetVotersIfAccessDecisionManagerHasNoVoters()
    {
        $strategy = MainConfiguration::STRATEGY_AFFIRMATIVE;

        $accessDecisionManager = $this->createStub(TraceableAccessDecisionManager::class);

        $accessDecisionManager
            ->method('getStrategy')
            ->willReturn($strategy);

        $accessDecisionManager
            ->method('getVoters')
            ->willReturn([]);

        $accessDecisionManager
            ->method('getDecisionLog')
            ->willReturn([[
                'attributes' => ['view'],
                'object' => new \stdClass(),
                'result' => true,
                'voterDetails' => [],
            ]]);

        $dataCollector = new SecurityDataCollector(null, null, null, $accessDecisionManager, null, null);

        $dataCollector->collect(new Request(), new Response());
        $dataCollector->lateCollect();

        $this->assertSame([], $dataCollector->getVoters()->getValue());
    }

    public function testLateCollectReportsTheDecisionsMadeBeforeCollect()
    {
        $dispatcher = new EventDispatcher();
        $accessDecisionManager = new TraceableAccessDecisionManager(new AccessDecisionManager([
            new TraceableVoter(new RoleVoter(), $dispatcher),
            new TraceableVoter(new AuthenticatedVoter(new AuthenticationTrustResolver()), $dispatcher),
        ]));
        $dispatcher->addSubscriber(new VoteListener($accessDecisionManager));
        $token = new UsernamePasswordToken(new InMemoryUser('jane', 'password'), 'main', ['ROLE_USER']);

        $accessDecisionManager->decide($token, ['ROLE_USER']);

        $dataCollector = new SecurityDataCollector(null, null, null, $accessDecisionManager);
        $dataCollector->collect(new Request(), new Response());

        $accessDecisionManager->decide($token, ['IS_AUTHENTICATED']);

        $dataCollector->lateCollect();

        $decisionLog = $dataCollector->getAccessDecisionLog()->getValue(true);
        $this->assertCount(1, $decisionLog);
        $this->assertSame(['ROLE_USER'], $decisionLog[0]['attributes']);
        $this->assertSame([RoleVoter::class], array_column($decisionLog[0]['voter_details'], 'class'));
        $this->assertSame([RoleVoter::class], $dataCollector->getVoters()->getValue(true));
    }

    public function testLateCollectAfterUnserialize()
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('jane', 'password', ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']));

        $collector = new SecurityDataCollector($tokenStorage, $this->getRoleHierarchy());
        $collector->collect(new Request(), new Response());
        $collector->lateCollect();

        $collector = unserialize(serialize($collector));
        $collector->lateCollect();

        $this->assertSame(UsernamePasswordToken::class, $collector->getTokenClass()->getValue());
        $this->assertStringContainsString('ROLE_ADMIN', $collector->getRolesDiagram());
    }

    public static function provideRoles(): array
    {
        return [
            // Basic roles
            [
                ['ROLE_USER'],
                ['ROLE_USER'],
                [],
            ],
            // Inherited roles
            [
                ['ROLE_ADMIN'],
                ['ROLE_ADMIN'],
                ['ROLE_USER', 'ROLE_ALLOWED_TO_SWITCH'],
            ],
            [
                ['ROLE_ADMIN', 'ROLE_OPERATOR'],
                ['ROLE_ADMIN', 'ROLE_OPERATOR'],
                ['ROLE_USER', 'ROLE_ALLOWED_TO_SWITCH'],
            ],
        ];
    }

    /**
     * @return array{0: SecurityDataCollector, 1: Request}
     */
    private function createLogoutCollector(string $logoutPath, RouteCollection $routes, RequestContext $context, bool $withUrlMatcher = true, array $csrfFieldAttr = ['data-controller' => 'csrf-protection'], ?UrlMatcherInterface $urlMatcher = null): array
    {
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('hhamon', 'P4$$w0rD', ['ROLE_USER']), 'main', ['ROLE_USER']));

        $request = Request::create('/profile');
        $request->setMethod($context->getMethod());
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $csrfTokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('getToken')->willReturn(new CsrfToken('logout', 'T0K3N'));

        $logoutUrlGenerator = new LogoutUrlGenerator($requestStack, new UrlGenerator($routes, $context), $tokenStorage);
        $logoutUrlGenerator->registerListener('main', $logoutPath, 'logout', '_csrf_token', $csrfTokenManager);

        $collector = new SecurityDataCollector($tokenStorage, null, $logoutUrlGenerator, null, null, null, null, new MermaidDumper(), $withUrlMatcher ? $urlMatcher ?? new UrlMatcher($routes, $context) : null, $csrfFieldAttr);

        return [$collector, $request];
    }

    private function getRoleHierarchy()
    {
        return new RoleHierarchy([
            'ROLE_ADMIN' => ['ROLE_USER', 'ROLE_ALLOWED_TO_SWITCH'],
            'ROLE_OPERATOR' => ['ROLE_USER'],
        ]);
    }
}

final class DummyVoter implements VoterInterface
{
    public function vote(TokenInterface $token, mixed $subject, array $attributes, ?Vote $vote = null): int
    {
    }
}
