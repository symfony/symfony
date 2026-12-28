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
use Symfony\Component\Config\Exception\LoaderLoadException;
use Symfony\Component\Config\Loader\DelegatingLoader;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\Config\Loader\LoaderResolver;

class DelegatingLoaderTest extends TestCase
{
    public function testGetSetResolver()
    {
        $resolver = new LoaderResolver();
        $loader = new DelegatingLoader($resolver);
        $this->assertSame($resolver, $loader->getResolver(), '->getResolver() gets the resolver loader');
        $loader->setResolver($resolver = new LoaderResolver());
        $this->assertSame($resolver, $loader->getResolver(), '->setResolver() sets the resolver loader');
    }

    public function testSupports()
    {
        $loader1 = $this->createMock(LoaderInterface::class);
        $loader1->expects($this->once())->method('supports')->with('foo', 'xml')->willReturn(true);
        $loader = new DelegatingLoader(new LoaderResolver([$loader1]));
        $this->assertTrue($loader->supports('foo', 'xml'), '->supports() returns true if the resource is loadable');

        $loader1 = $this->createMock(LoaderInterface::class);
        $loader1->expects($this->once())->method('supports')->willReturn(false);
        $loader = new DelegatingLoader(new LoaderResolver([$loader1]));
        $this->assertFalse($loader->supports('foo.foo'), '->supports() returns false if the resource is not loadable');
    }

    public function testLoad()
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->once())->method('supports')->with('foo', 'xml')->willReturn(true);
        $loader->expects($this->once())->method('load')->with('foo', 'xml')->willReturn(['bar']);
        $delegatingLoader = new DelegatingLoader(new LoaderResolver([$loader]));

        $this->assertSame(['bar'], $delegatingLoader->load('foo', 'xml'));
    }

    public function testLoadThrowsAnExceptionIfTheResourceCannotBeLoaded()
    {
        $loader = $this->createMock(LoaderInterface::class);
        $loader->expects($this->once())->method('supports')->with('foo', 'unknown')->willReturn(false);
        $loader->expects($this->never())->method('load');
        $delegatingLoader = new DelegatingLoader(new LoaderResolver([$loader]));

        $this->expectException(LoaderLoadException::class);
        $this->expectExceptionMessage('Make sure there is a loader supporting the "unknown" type.');

        $delegatingLoader->load('foo', 'unknown');
    }
}
