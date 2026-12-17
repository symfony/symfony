<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\SecurityBundle\Tests\Security;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security\FirewallConfig;
use Symfony\Bundle\SecurityBundle\Security\FirewallContext;
use Symfony\Bundle\SecurityBundle\Security\FirewallMap;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\Security\Http\Firewall\ExceptionListener;
use Symfony\Component\Security\Http\Firewall\LogoutListener;

class FirewallMapTest extends TestCase
{
    private const ATTRIBUTE_FIREWALL_CONTEXT = '_firewall_context';

    public function testGetListenersWithEmptyMap()
    {
        $request = new Request();

        $map = [];
        $container = $this->createMock(Container::class);
        $container->expects($this->never())->method('get');

        $firewallMap = new FirewallMap($container, $map);

        $this->assertEquals([[], null, null], $firewallMap->getListeners($request));
        $this->assertNull($firewallMap->getFirewallConfig($request));
        $this->assertFalse($request->attributes->has(self::ATTRIBUTE_FIREWALL_CONTEXT));
    }

    public function testGetListenersWithInvalidParameter()
    {
        $request = new Request();
        $request->attributes->set(self::ATTRIBUTE_FIREWALL_CONTEXT, 'foo');

        $map = [];
        $container = $this->createMock(Container::class);
        $container->expects($this->never())->method('get');

        $firewallMap = new FirewallMap($container, $map);

        $this->assertEquals([[], null, null], $firewallMap->getListeners($request));
        $this->assertNull($firewallMap->getFirewallConfig($request));
        $this->assertFalse($request->attributes->has(self::ATTRIBUTE_FIREWALL_CONTEXT));
        $this->assertFalse($request->attributes->has('_stateless'));
    }

    public function testGetListenersWithFirewallAttribute()
    {
        $request = new Request(attributes: ['_firewall' => 'main']);

        $firewallConfig = new FirewallConfig('main', 'user_checker');
        $listener = static function (): void {};
        $exceptionListener = $this->createStub(ExceptionListener::class);
        $logoutListener = $this->createStub(LogoutListener::class);
        $firewallContext = new FirewallContext([$listener], $exceptionListener, $logoutListener, $firewallConfig);

        $matcher = $this->createMock(RequestMatcherInterface::class);
        $matcher->expects($this->never())
            ->method('matches');

        $container = new Container();
        $container->set('security.firewall.map.context.main', $firewallContext);

        $firewallMap = new FirewallMap($container, ['security.firewall.map.context.main' => $matcher]);

        $this->assertEquals([[$listener], $exceptionListener, $logoutListener], $firewallMap->getListeners($request));
        $this->assertEquals($firewallConfig, $firewallMap->getFirewallConfig($request));
        $this->assertEquals('security.firewall.map.context.main', $request->attributes->get(self::ATTRIBUTE_FIREWALL_CONTEXT));
    }

    public function testGetListenersWithUnknownFirewallAttributeThrows()
    {
        $request = new Request(attributes: ['_firewall' => 'mian']);

        $map = new FirewallMap(new Container(), ['security.firewall.map.context.main' => null]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Invalid firewall "mian" requested by the route: no firewall with this name is configured.');
        $map->getListeners($request);
    }

    public function testGetListenersWithNonStringFirewallAttributeThrows()
    {
        $request = new Request(attributes: ['_firewall' => ['main']]);

        $map = new FirewallMap(new Container(), []);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The "_firewall" route default must be a non-empty string, "array" given.');
        $map->getListeners($request);
    }

    #[DataProvider('providesStatefulStatelessRequests')]
    public function testGetListeners(Request $request, bool $expectedState)
    {
        $firewallConfig = new FirewallConfig('main', 'user_checker', null, true, true);
        $listener = static function (): void {};
        $exceptionListener = $this->createStub(ExceptionListener::class);
        $logoutListener = $this->createStub(LogoutListener::class);
        $firewallContext = new FirewallContext([$listener], $exceptionListener, $logoutListener, $firewallConfig);

        $matcher = $this->createMock(RequestMatcherInterface::class);
        $matcher->expects($this->once())
            ->method('matches')
            ->with($request)
            ->willReturn(true);

        $container = new Container();
        $container->set('security.firewall.map.context.foo', $firewallContext);

        $firewallMap = new FirewallMap($container, ['security.firewall.map.context.foo' => $matcher]);

        $this->assertEquals([[$listener], $exceptionListener, $logoutListener], $firewallMap->getListeners($request));
        $this->assertEquals($firewallConfig, $firewallMap->getFirewallConfig($request));
        $this->assertEquals('security.firewall.map.context.foo', $request->attributes->get(self::ATTRIBUTE_FIREWALL_CONTEXT));
        $this->assertEquals($expectedState, $request->attributes->get('_stateless'));
    }

    public static function providesStatefulStatelessRequests(): \Generator
    {
        yield [new Request(), false];
        yield [new Request([], [], ['_stateless' => false]), false];
        yield [new Request([], [], ['_stateless' => true]), true];
    }
}
