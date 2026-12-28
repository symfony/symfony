<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Loader;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Exception\LoaderLoadException;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Config\Loader\LoaderResolverInterface;
use Symfony\Component\Routing\Loader\DelegatingLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouteCompiler;

class DelegatingLoaderTest extends TestCase
{
    public function testNestedLoadIsRejectedButCanBeRetriedAfterwards()
    {
        $routes = new RouteCollection();
        $loader = $this->createStub(LoaderInterface::class);
        $loader->method('supports')->willReturn(true);
        $delegatingLoader = new DelegatingLoader(new LoaderResolver([$loader]));
        $loader->method('load')->willReturnCallback(static fn (string $resource) => 'routes.yaml' === $resource ? $delegatingLoader->load('nested.yaml') : $routes);

        try {
            $delegatingLoader->load('routes.yaml');
            $this->fail('A nested load should throw a LoaderLoadException.');
        } catch (LoaderLoadException $e) {
            $this->assertStringContainsString('nested.yaml', $e->getMessage());
        }

        $this->assertSame($routes, $delegatingLoader->load('nested.yaml'));
    }

    public function testLoadDefaultOptions()
    {
        $loaderResolver = $this->createMock(LoaderResolverInterface::class);

        $loader = $this->createMock(LoaderInterface::class);

        $loaderResolver->expects($this->once())
            ->method('resolve')
            ->willReturn($loader);

        $routeCollection = new RouteCollection();
        $routeCollection->add('foo', new Route('/', [], [], ['utf8' => false]));
        $routeCollection->add('bar', new Route('/', [], ['_locale' => 'de'], ['foo' => 123]));

        $loader->expects($this->once())
            ->method('load')
            ->willReturn($routeCollection);

        $delegatingLoader = new DelegatingLoader($loaderResolver, ['utf8' => true], ['_locale' => 'fr|en']);

        $loadedRouteCollection = $delegatingLoader->load('foo');
        $this->assertCount(2, $loadedRouteCollection);

        $expected = [
            'compiler_class' => RouteCompiler::class,
            'utf8' => false,
        ];
        $this->assertSame($expected, $routeCollection->get('foo')->getOptions());
        $this->assertSame(['_locale' => 'fr|en'], $routeCollection->get('foo')->getRequirements());

        $expected = [
            'compiler_class' => RouteCompiler::class,
            'foo' => 123,
            'utf8' => true,
        ];
        $this->assertSame($expected, $routeCollection->get('bar')->getOptions());
        $this->assertSame(['_locale' => 'de'], $routeCollection->get('bar')->getRequirements());
    }

    public function testProcessorsGetTheRoutesAfterTheDefaultOptionsAndRequirements()
    {
        $routeCollection = new RouteCollection();
        $routeCollection->add('foo', new Route('/'));

        $loader = $this->createStub(LoaderInterface::class);
        $loader->method('supports')->willReturn(true);
        $loader->method('load')->willReturn($routeCollection);

        $calls = [];
        $delegatingLoader = new DelegatingLoader(new LoaderResolver([$loader]), ['utf8' => true], ['_locale' => 'fr|en'], [
            static function (RouteCollection $routes) use (&$calls) {
                $calls[] = ['first', $routes->get('foo')->getOption('utf8'), $routes->get('foo')->getRequirement('_locale')];
            },
            static function (RouteCollection $routes) use (&$calls) {
                $calls[] = ['second', $routes->get('foo')->getOption('utf8'), $routes->get('foo')->getRequirement('_locale')];
            },
        ]);

        $this->assertSame($routeCollection, $delegatingLoader->load('routes.yaml'));
        $this->assertSame([['first', true, 'fr|en'], ['second', true, 'fr|en']], $calls);
    }
}
