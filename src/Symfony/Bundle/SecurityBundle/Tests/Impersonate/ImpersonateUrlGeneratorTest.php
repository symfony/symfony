<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Impersonate;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Impersonate\ImpersonateUrlGenerator;

class ImpersonateUrlGeneratorTest extends TestCase
{
    private const CSRF_CONFIG = [
        'parameter' => '_switch_user',
        'enable_csrf' => true,
        'csrf_parameter' => '_token',
        'csrf_token_id' => 'impersonate',
    ];

    public function testUrlsAreBuiltFromTheCurrentUriWhenNoPathIsConfigured()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user']);

        $this->assertSame('/profile?page=2&_switch_user=kuba', $generator->generateImpersonationPath('kuba'));
        $this->assertSame('http://localhost/profile?page=2&_switch_user=kuba', $generator->generateImpersonationUrl('kuba'));
    }

    public function testUrlsAreBuiltFromTheGivenTargetWhenNoPathIsConfigured()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user']);

        $this->assertSame('/dashboard?_switch_user=kuba', $generator->generateImpersonationPath('kuba', '/dashboard'));
        $this->assertSame('http://localhost/dashboard?_switch_user=kuba', $generator->generateImpersonationUrl('kuba', '/dashboard'));
    }

    public function testExitUrlsAreBuiltFromTheGivenTargetWhenNoPathIsConfigured()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user'], true);

        $this->assertSame('/dashboard?_switch_user=_exit', $generator->generateExitPath('/dashboard'));
        $this->assertSame('http://localhost/dashboard?_switch_user=_exit', $generator->generateExitUrl('/dashboard'));
        $this->assertSame('/profile?page=2&_switch_user=_exit', $generator->generateExitPath());
    }

    public function testExitUrlsEncodeTheLeadingDoubleSlashOfTheCurrentUri()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user'], true, requestUri: '//example.com/profile');

        $this->assertSame('/%2Fexample.com/profile?_switch_user=_exit', $generator->generateExitPath());
        $this->assertSame('http://localhost/%2Fexample.com/profile?_switch_user=_exit', $generator->generateExitUrl());
        $this->assertSame('//example.com/profile?_switch_user=_exit', $generator->generateExitPath('//example.com/profile'));

        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user'], true, requestUri: '//example.com/profile');

        $this->assertSame('/switch-user?_switch_user=_exit&_target_path=%2F%252Fexample.com%2Fprofile', $generator->generateExitPath());
    }

    #[DataProvider('provideCurrentUrisThatStartWithAHost')]
    public function testExitPathsEncodeTheHostThatBrowsersReadInTheCurrentUri(string $requestUri, string $exitPath)
    {
        $this->assertSame($exitPath, $this->createGenerator(['parameter' => '_switch_user'], true, requestUri: $requestUri)->generateExitPath());
    }

    public static function provideCurrentUrisThatStartWithAHost(): iterable
    {
        yield ['/\example.com/profile', '/%5Cexample.com/profile?_switch_user=_exit'];
        yield ["/\t/example.com/profile", "/\t%2Fexample.com/profile?_switch_user=_exit"];
        yield ["/\r\n\\example.com/profile", "/\r\n%5Cexample.com/profile?_switch_user=_exit"];
    }

    public function testUrlsAreBuiltFromTheConfiguredPath()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user']);

        $this->assertSame('/switch-user?_switch_user=kuba&_target_path=%2Fprofile%3Fpage%3D2', $generator->generateImpersonationPath('kuba'));
        $this->assertSame('http://localhost/switch-user?_switch_user=kuba&_target_path=%2Fprofile%3Fpage%3D2', $generator->generateImpersonationUrl('kuba'));
    }

    public function testUrlsAreBuiltFromTheGivenTargetWhenAPathIsConfigured()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user']);

        $this->assertSame('/switch-user?_switch_user=kuba&_target_path=%2Fdashboard', $generator->generateImpersonationPath('kuba', '/dashboard'));
        $this->assertSame('http://localhost/switch-user?_switch_user=kuba&_target_path=%2Fdashboard', $generator->generateImpersonationUrl('kuba', '/dashboard'));
    }

    public function testUrlsAreBuiltFromTheConfiguredRoute()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => 'app_switch_user']);

        $this->assertSame('/switch-user?_switch_user=kuba&_target_path=%2Fprofile%3Fpage%3D2', $generator->generateImpersonationPath('kuba'));
        $this->assertSame('http://localhost/switch-user?_switch_user=kuba&_target_path=%2Fprofile%3Fpage%3D2', $generator->generateImpersonationUrl('kuba'));
    }

    public function testUrlsLeaveTheRedirectToTheTargetRouteWhenAPathIsConfigured()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user', 'target_route' => 'app_dashboard']);

        $this->assertSame('/switch-user?_switch_user=kuba', $generator->generateImpersonationPath('kuba'));
        $this->assertSame('/switch-user?_switch_user=kuba&_target_path=%2Fprofile', $generator->generateImpersonationPath('kuba', '/profile'));
        $this->assertSame([
            'action' => '/switch-user',
            'fields' => ['_switch_user' => 'kuba'],
            'csrf_field' => null,
        ], $generator->generateImpersonationForm('kuba'));
    }

    public function testExitUrlsIgnoreTheTargetRouteWhenAPathIsConfigured()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user', 'target_route' => 'app_dashboard'], true);

        $this->assertSame('/switch-user?_switch_user=_exit&_target_path=%2Fprofile%3Fpage%3D2', $generator->generateExitPath());
    }

    public function testExitUrlsAreBuiltFromTheConfiguredPath()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user'], true);

        $this->assertSame('/switch-user?_switch_user=_exit&_target_path=%2Fprofile%3Fpage%3D2', $generator->generateExitPath());
        $this->assertSame('/switch-user?_switch_user=_exit&_target_path=%2Fdashboard', $generator->generateExitPath('/dashboard'));
        $this->assertSame('http://localhost/switch-user?_switch_user=_exit&_target_path=%2Fdashboard', $generator->generateExitUrl('/dashboard'));
    }

    public function testCsrfTokenIsAppendedWhenTheFirewallEnablesIt()
    {
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->expects($this->atLeastOnce())
            ->method('getToken')->with('impersonate')
            ->willReturn(new CsrfToken('impersonate', 'T0K3N'));

        $generator = $this->createGenerator(self::CSRF_CONFIG, true, $csrfTokenManager);

        $this->assertSame('/profile?page=2&_switch_user=kuba&_token=T0K3N', $generator->generateImpersonationPath('kuba'));
        $this->assertSame('/profile?page=2&_switch_user=_exit&_token=T0K3N', $generator->generateExitPath());
    }

    public function testCsrfTokenIsNotAppendedWhenTheFirewallDoesNotEnableIt()
    {
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->expects($this->never())->method('getToken');

        $generator = $this->createGenerator(['parameter' => '_switch_user'], false, $csrfTokenManager);

        $this->assertSame('/profile?page=2&_switch_user=kuba', $generator->generateImpersonationPath('kuba'));
    }

    public function testAnExceptionIsThrownWithoutACsrfTokenManager()
    {
        $generator = $this->createGenerator(self::CSRF_CONFIG);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unable to generate the impersonate URLs without a CSRF token manager.');

        $generator->generateImpersonationPath('kuba');
    }

    public function testExitUrlsAreEmptyWhenNotImpersonating()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user']);

        $this->assertSame('', $generator->generateExitPath());
        $this->assertSame('', $generator->generateExitUrl());
    }

    public function testFormPartsAreBuiltFromTheCurrentUriWhenNoPathIsConfigured()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user']);

        $this->assertSame([
            'action' => '/profile?page=2',
            'fields' => ['_switch_user' => 'kuba'],
            'csrf_field' => null,
        ], $generator->generateImpersonationForm('kuba'));
    }

    public function testFormPartsAreBuiltFromTheConfiguredPath()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user']);

        $this->assertSame([
            'action' => '/switch-user',
            'fields' => ['_switch_user' => 'kuba', '_target_path' => '/profile?page=2'],
            'csrf_field' => null,
        ], $generator->generateImpersonationForm('kuba'));
    }

    public function testFormPartsAreBuiltFromTheConfiguredRoute()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => 'app_switch_user']);

        $this->assertSame([
            'action' => '/switch-user',
            'fields' => ['_switch_user' => 'kuba', '_target_path' => '/profile?page=2'],
            'csrf_field' => null,
        ], $generator->generateImpersonationForm('kuba'));
    }

    public function testFormFieldsCarryATokenOfTheCsrfTokenManagerOfTheFirewall()
    {
        $csrfTokenManager = $this->createMock(CsrfTokenManagerInterface::class);
        $csrfTokenManager->expects($this->once())
            ->method('getToken')->with('impersonate')
            ->willReturn(new CsrfToken('impersonate', 'T0K3N'));

        $generator = $this->createGenerator(self::CSRF_CONFIG + ['path' => '/switch-user'], false, $csrfTokenManager);

        $this->assertSame([
            'action' => '/switch-user',
            'fields' => ['_switch_user' => 'kuba', '_token' => 'T0K3N', '_target_path' => '/profile?page=2'],
            'csrf_field' => '_token',
        ], $generator->generateImpersonationForm('kuba'));
    }

    public function testFormPartsTargetTheGivenUri()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user']);

        $this->assertSame([
            'action' => '/switch-user',
            'fields' => ['_switch_user' => 'kuba', '_target_path' => '/dashboard'],
            'csrf_field' => null,
        ], $generator->generateImpersonationForm('kuba', '/dashboard'));
    }

    public function testExitFormPartsTargetTheGivenUri()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user'], true);

        $this->assertSame([
            'action' => '/switch-user',
            'fields' => ['_switch_user' => '_exit', '_target_path' => '/dashboard'],
            'csrf_field' => null,
        ], $generator->generateExitForm('/dashboard'));
    }

    public function testExitFormPartsAreEmptyWhenNotImpersonating()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => '/switch-user']);

        $this->assertSame(['action' => '', 'fields' => [], 'csrf_field' => null], $generator->generateExitForm());
    }

    public function testParametersTheRouteTakesAsPlaceholdersStayOutOfTheFormFields()
    {
        $generator = $this->createGenerator(['parameter' => '_switch_user', 'path' => 'app_switch_user_restful']);

        $this->assertSame([
            'action' => '/switch-user/kuba',
            'fields' => ['_target_path' => '/profile?page=2'],
            'csrf_field' => null,
        ], $generator->generateImpersonationForm('kuba'));
        $this->assertSame('/switch-user/kuba?_target_path=%2Fprofile%3Fpage%3D2', $generator->generateImpersonationPath('kuba'));
    }

    public function testFormNamesNoCsrfFieldWhenTheRouteTakesTheTokenAsAPlaceholder()
    {
        $csrfTokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('getToken')->willReturn(new CsrfToken('impersonate', 'T0K3N'));

        $generator = $this->createGenerator(self::CSRF_CONFIG + ['path' => 'app_switch_user_token'], false, $csrfTokenManager);

        $this->assertSame([
            'action' => '/switch-user/T0K3N',
            'fields' => ['_switch_user' => 'kuba', '_target_path' => '/profile?page=2'],
            'csrf_field' => null,
        ], $generator->generateImpersonationForm('kuba'));
    }

    private function createGenerator(array $switchUser, bool $impersonating = false, ?CsrfTokenManagerInterface $csrfTokenManager = null, ?string $requestUri = null): ImpersonateUrlGenerator
    {
        $requestStack = new RequestStack();
        $requestStack->push(null === $requestUri ? Request::create('/profile?page=2') : new Request([], [], [], [], [], ['HTTP_HOST' => 'localhost', 'REQUEST_URI' => $requestUri]));

        $firewallMap = $this->createStub(FirewallMap::class);
        $firewallMap->method('getFirewallConfig')->willReturn(new FirewallConfig('main', 'security.user_checker', switchUser: $switchUser));

        $originalToken = new UsernamePasswordToken(new InMemoryUser('admin', ''), 'main');
        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken($impersonating ? new SwitchUserToken(new InMemoryUser('kuba', ''), 'main', [], $originalToken) : $originalToken);

        $routes = new RouteCollection();
        $routes->add('app_switch_user', new Route('/switch-user'));
        $routes->add('app_switch_user_restful', new Route('/switch-user/{_switch_user}'));
        $routes->add('app_switch_user_token', new Route('/switch-user/{_token}'));

        return new ImpersonateUrlGenerator($requestStack, $firewallMap, $tokenStorage, new UrlGenerator($routes, new RequestContext()), $csrfTokenManager);
    }
}
