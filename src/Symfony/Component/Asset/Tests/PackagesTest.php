<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Asset\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\Exception\InvalidArgumentException;
use Symfony\Component\Asset\Exception\LogicException;
use Symfony\Component\Asset\Package;
use Symfony\Component\Asset\PackageInterface;
use Symfony\Component\Asset\Packages;
use Symfony\Component\Asset\VersionStrategy\StaticVersionStrategy;

class PackagesTest extends TestCase
{
    public function testGetterSetters()
    {
        $packages = new Packages();
        $packages->setDefaultPackage($default = $this->createStub(PackageInterface::class));
        $packages->addPackage('a', $a = $this->createStub(PackageInterface::class));

        $this->assertSame($default, $packages->getPackage());
        $this->assertSame($a, $packages->getPackage('a'));

        $packages = new Packages($default, ['a' => $a]);

        $this->assertSame($default, $packages->getPackage());
        $this->assertSame($a, $packages->getPackage('a'));
    }

    public function testGetVersion()
    {
        $packages = new Packages(
            new Package(new StaticVersionStrategy('default')),
            ['a' => new Package(new StaticVersionStrategy('a'))]
        );

        $this->assertSame('default', $packages->getVersion('/foo'));
        $this->assertSame('a', $packages->getVersion('/foo', 'a'));
    }

    public function testGetUrl()
    {
        $packages = new Packages(
            new Package(new StaticVersionStrategy('default')),
            new \ArrayIterator(['a' => new Package(new StaticVersionStrategy('a'))])
        );

        $this->assertSame('/foo?default', $packages->getUrl('/foo'));
        $this->assertSame('/foo?a', $packages->getUrl('/foo', 'a'));
    }

    public function testNamedPackageWorksWithoutDefault()
    {
        $packages = new Packages(null, ['images' => new Package(new StaticVersionStrategy('v1'))]);

        $this->assertSame('v1', $packages->getVersion('/logo.svg', 'images'));
        $this->assertSame('/logo.svg?v1', $packages->getUrl('/logo.svg', 'images'));
    }

    public function testNamedPackageDoesNotBecomeTheDefault()
    {
        $packages = new Packages(null, ['images' => new Package(new StaticVersionStrategy('v1'))]);

        $this->expectException(LogicException::class);
        $packages->getUrl('/logo.svg');
    }

    public function testReplacingNamedPackageLeavesDefaultUnchanged()
    {
        $default = new Package(new StaticVersionStrategy('v1'));
        $packages = new Packages($default, ['images' => $default]);
        $packages->addPackage('images', new Package(new StaticVersionStrategy('v2')));

        $this->assertSame('/logo.svg?v2', $packages->getUrl('/logo.svg', 'images'));
        $this->assertSame('/logo.svg?v1', $packages->getUrl('/logo.svg'));
    }

    public function testNoDefaultPackage()
    {
        $this->expectException(LogicException::class);
        (new Packages())->getPackage();
    }

    public function testUndefinedPackage()
    {
        $this->expectException(InvalidArgumentException::class);
        (new Packages())->getPackage('a');
    }
}
