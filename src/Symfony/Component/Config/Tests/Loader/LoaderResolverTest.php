<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Tests\Loader;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Loader\LoaderResolver;

class LoaderResolverTest extends TestCase
{
    public function testConstructor()
    {
        $resolver = new LoaderResolver([
            $loader = $this->createStub(LoaderInterface::class),
        ]);

        $this->assertEquals([$loader], $resolver->getLoaders(), '__construct() takes an array of loaders as its first argument');
    }

    public function testResolve()
    {
        $loader = $this->createStub(LoaderInterface::class);
        $resolver = new LoaderResolver([$loader]);
        $this->assertFalse($resolver->resolve('foo.foo'), '->resolve() returns false if no loader is able to load the resource');

        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->once())->method('supports')->willReturn(true);
        $resolver = new LoaderResolver([$loader]);
        $this->assertEquals($loader, $resolver->resolve(static function () {}), '->resolve() returns the loader for the given resource');
    }

    public function testResolveStopsAtFirstSupportingLoader()
    {
        $unsupported = $this->createMock(LoaderInterface::class);
        $unsupported->expects($this->once())->method('supports')->with('routes', 'xml')->willReturn(false);
        $supported = $this->createMock(LoaderInterface::class);
        $supported->expects($this->once())->method('supports')->with('routes', 'xml')->willReturn(true);
        $unused = $this->createMock(LoaderInterface::class);
        $unused->expects($this->never())->method('supports');

        $resolver = new LoaderResolver([$unsupported, $supported, $unused]);

        $this->assertSame($supported, $resolver->resolve('routes', 'xml'));
    }

    public function testAddLoader()
    {
        $resolver = new LoaderResolver();
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->once())->method('setResolver')->with($this->identicalTo($resolver));

        $resolver->addLoader($loader);

        $this->assertSame([$loader], $resolver->getLoaders());
    }
}
