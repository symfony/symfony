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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Asset\Context\ContextInterface;
use Symfony\Component\Asset\PathPackage;
use Symfony\Component\Asset\VersionStrategy\EmptyVersionStrategy;
use Symfony\Component\Asset\VersionStrategy\StaticVersionStrategy;
use Symfony\Component\Asset\VersionStrategy\VersionStrategyInterface;

class PathPackageTest extends TestCase
{
    #[DataProvider('getConfigs')]
    public function testGetUrl($basePath, $format, $path, $expected)
    {
        $package = new PathPackage($basePath, new StaticVersionStrategy('v1', $format));
        $this->assertSame($expected, $package->getUrl($path));
    }

    public static function getConfigs()
    {
        $svg = 'data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22/%3E';

        return [
            ['/foo', '', 'http://example.com/foo', 'http://example.com/foo'],
            ['/foo', '', 'https://example.com/foo', 'https://example.com/foo'],
            ['/foo', '', '//example.com/foo', '//example.com/foo'],
            ['/foo', '', $svg, $svg],
            ['/foo', '', 'HTTPS://example.com/a.js', 'HTTPS://example.com/a.js'],
            ['/foo', '', 'web+demo://example.com/a.js', 'web+demo://example.com/a.js'],
            ['/foo', '', 'proxy/https://example.com/a.js', '/foo/proxy/https://example.com/a.js?v1'],

            ['', '', '/foo', '/foo?v1'],

            ['/foo', '', '/bar', '/bar?v1'],
            ['/foo', '', 'bar', '/foo/bar?v1'],
            ['/media', '%s', 'thumbnail?src=https://example.com/photo.jpg', '/media/thumbnail?src=https://example.com/photo.jpg'],
            ['foo', '', 'bar', '/foo/bar?v1'],
            ['0', '', 'bar', '/0/bar?v1'],
            ['foo/', '', 'bar', '/foo/bar?v1'],
            ['/foo/', '', 'bar', '/foo/bar?v1'],

            ['/foo', 'version-%2$s/%1$s', '/bar', '/version-v1/bar'],
            ['/foo', 'version-%2$s/%1$s', 'bar', '/foo/version-v1/bar'],
            ['/foo', 'version-%2$s/%1$s', 'bar/', '/foo/version-v1/bar/'],
            ['/foo', 'version-%2$s/%1$s', '/bar/', '/version-v1/bar/'],
        ];
    }

    #[DataProvider('getContextConfigs')]
    public function testGetUrlWithContext($basePathRequest, $basePath, $format, $path, $expected)
    {
        $package = new PathPackage($basePath, new StaticVersionStrategy('v1', $format), $this->getContext($basePathRequest));

        $this->assertSame($expected, $package->getUrl($path));
    }

    public static function getContextConfigs()
    {
        return [
            ['', '/foo', '', '/baz', '/baz?v1'],
            ['', '/foo', '', 'baz', '/foo/baz?v1'],
            ['', 'foo', '', 'baz', '/foo/baz?v1'],
            ['', 'foo/', '', 'baz', '/foo/baz?v1'],
            ['', '/foo/', '', 'baz', '/foo/baz?v1'],

            ['/bar', '/foo', '', '/baz', '/baz?v1'],
            ['/bar', '/foo', '', 'baz', '/bar/foo/baz?v1'],
            ['/bar', 'foo', '', 'baz', '/bar/foo/baz?v1'],
            ['/bar', 'foo/', '', 'baz', '/bar/foo/baz?v1'],
            ['/bar', '/foo/', '', 'baz', '/bar/foo/baz?v1'],
        ];
    }

    public function testUnchangedRelativePathIsCheckedOnlyOnce()
    {
        $package = new class('/assets', new EmptyVersionStrategy()) extends PathPackage {
            public int $checks = 0;

            protected function isAbsoluteUrl(string $url): bool
            {
                ++$this->checks;

                return parent::isAbsoluteUrl($url);
            }
        };

        $this->assertSame('/assets/img/item.webp', $package->getUrl('img/item.webp'));
        $this->assertSame(1, $package->checks);
    }

    public function testVersionStrategyCanReturnRootRelativePath()
    {
        $strategy = $this->createStub(VersionStrategyInterface::class);
        $strategy->method('applyVersion')->willReturn('/build/main.abc.css');
        $package = new PathPackage('/assets', $strategy);

        $this->assertSame('/build/main.abc.css', $package->getUrl('main.css'));
    }

    public function testVersionStrategyGivesAbsoluteURL()
    {
        $versionStrategy = $this->createStub(VersionStrategyInterface::class);
        $versionStrategy
            ->method('applyVersion')
            ->willReturn('https://cdn.com/bar/main.css');
        $package = new PathPackage('/subdirectory', $versionStrategy, $this->getContext('/bar'));

        $this->assertSame('https://cdn.com/bar/main.css', $package->getUrl('main.css'));
    }

    private function getContext($basePath)
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getBasePath')->willReturn($basePath);

        return $context;
    }
}
