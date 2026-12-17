<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Resources;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\RoutingExtension;
use Symfony\Bundle\SecurityBundle\DataCollector\SecurityDataCollector;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Bundle\WebProfilerBundle\Profiler\CodeExtension;
use Symfony\Bundle\WebProfilerBundle\Twig\WebProfilerExtension;
use Symfony\Component\ErrorHandler\ErrorRenderer\FileLinkFormatter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Dumper\MermaidDumper;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Impersonate\ImpersonateUrlGenerator;
use Symfony\Component\Security\Http\Logout\LogoutUrlGenerator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class SecurityToolbarTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(WebProfilerExtension::class)) {
            $this->markTestSkipped('The WebProfilerBundle is not installed.');
        }
    }

    public function testToolbarRendersFormsWhenTheRoutesOnlyAcceptPost()
    {
        $toolbar = $this->renderToolbar(['POST']);

        $this->assertStringContainsString('<form class="sf-toolbar-action-form" method="post" action="/logout"><input type="hidden" name="_csrf_token" value="T0K3N" data-controller="csrf-protection"><button type="submit">Logout</button></form>', $toolbar);
        $this->assertStringContainsString('<form class="sf-toolbar-action-form" method="post" action="/switch-user"><input type="hidden" name="_switch_user" value="_exit"><input type="hidden" name="_csrf_token" value="T0K3N" data-controller="csrf-protection"><input type="hidden" name="_target_path" value="/profile"><button type="submit">Exit impersonation</button></form>', $toolbar);
        $this->assertStringNotContainsString('<a href="/logout', $toolbar);
        $this->assertStringNotContainsString('<a href="/switch-user', $toolbar);
    }

    #[DataProvider('provideMethodsAcceptingGet')]
    public function testToolbarKeepsLinksWhenTheRoutesAcceptGet(array $methods)
    {
        $toolbar = $this->renderToolbar($methods);

        $this->assertStringContainsString('<a href="/logout?_csrf_token=T0K3N">Logout</a>', $toolbar);
        $this->assertStringContainsString('<a href="/switch-user?_switch_user=_exit&amp;_csrf_token=T0K3N&amp;_target_path=%2Fprofile">Exit impersonation</a>', $toolbar);
        $this->assertStringNotContainsString('<form', $toolbar);
    }

    public static function provideMethodsAcceptingGet(): iterable
    {
        yield 'GET only' => [['GET']];
        yield 'GET and POST' => [['GET', 'POST']];
        yield 'any method' => [[]];
    }

    public function testToolbarRendersTheCsrfFieldAttributesLikeTheButtonHelpers()
    {
        $toolbar = $this->renderToolbar(['POST'], ['data-x' => '"><b>', 'type' => 'text', 'name' => 'other', 'value' => 'other', 'disabled' => true, 'hidden' => false]);

        $this->assertStringContainsString('<input type="hidden" name="_csrf_token" value="T0K3N" data-x="&quot;&gt;&lt;b&gt;" disabled="disabled">', $toolbar);
    }

    private function renderToolbar(array $methods, array $csrfFieldAttr = ['data-controller' => 'csrf-protection']): string
    {
        $routes = new RouteCollection();
        $routes->add('app_logout', (new Route('/logout'))->setMethods($methods));
        $routes->add('app_switch_user', (new Route('/switch-user'))->setMethods($methods));
        $context = new RequestContext();

        $adminToken = new UsernamePasswordToken(new InMemoryUser('yceruto', 'P4$$w0rD', ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']);
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new SwitchUserToken(new InMemoryUser('hhamon', 'P4$$w0rD', ['ROLE_USER']), 'main', ['ROLE_USER'], $adminToken));

        $request = Request::create('/profile');
        $requestStack = new RequestStack();
        $requestStack->push($request);

        $csrfTokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('getToken')->willReturnCallback(static fn (string $id): CsrfToken => new CsrfToken($id, 'T0K3N'));

        $switchUser = ['parameter' => '_switch_user', 'path' => 'app_switch_user', 'enable_csrf' => true, 'csrf_parameter' => '_csrf_token', 'csrf_token_id' => 'switch_user'];
        $firewallMap = $this->createStub(FirewallMap::class);
        $firewallMap->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'security.user_checker.main', null, true, false, null, null, null, null, null, [], $switchUser));

        $urlGenerator = new UrlGenerator($routes, $context);
        $logoutUrlGenerator = new LogoutUrlGenerator($requestStack, $urlGenerator, $tokenStorage);
        $logoutUrlGenerator->registerListener('main', 'app_logout', 'logout', '_csrf_token', $csrfTokenManager);
        $impersonateUrlGenerator = new ImpersonateUrlGenerator($requestStack, $firewallMap, $tokenStorage, $urlGenerator, $csrfTokenManager);

        $collector = new SecurityDataCollector($tokenStorage, null, $logoutUrlGenerator, null, $firewallMap, null, $impersonateUrlGenerator, new MermaidDumper(), new UrlMatcher($routes, $context), $csrfFieldAttr);
        $collector->collect($request, new Response());
        $collector->lateCollect();
        $collector = unserialize(serialize($collector));

        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/Resources/views', 'Security');
        $loader->addPath(\dirname((new \ReflectionClass(WebProfilerExtension::class))->getFileName(), 2).'/Resources/views', 'WebProfiler');

        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addExtension(new WebProfilerExtension());
        $twig->addExtension(new CodeExtension(new FileLinkFormatter(), '', 'UTF-8'));
        $profilerRoutes = new RouteCollection();
        $profilerRoutes->add('_profiler', new Route('/_profiler/{token}'));
        $twig->addExtension(new RoutingExtension(new UrlGenerator($profilerRoutes, new RequestContext())));

        $toolbar = $twig
            ->load('@Security/Collector/security.html.twig')
            ->renderBlock('toolbar', ['collector' => $collector, 'profiler_url' => '/_profiler/abc', 'token' => 'abc', 'name' => 'security', 'profile_type' => 'request', 'request' => $request])
        ;

        return preg_replace('/>\s+</', '><', $toolbar);
    }
}
