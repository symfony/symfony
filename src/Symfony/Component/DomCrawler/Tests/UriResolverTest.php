<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DomCrawler\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\UriResolver;

class UriResolverTest extends TestCase
{
    #[DataProvider('provideResolverTests')]
    public function testResolver(string $uri, string $baseUri, string $expected)
    {
        $this->assertEquals($expected, UriResolver::resolve($uri, $baseUri));
    }

    public static function provideResolverTests()
    {
        return [
            ['/foo', 'http://localhost/bar/foo/', 'http://localhost/foo'],
            ['/foo', 'http://localhost/bar/foo', 'http://localhost/foo'],
            ['
            /foo', 'http://localhost/bar/foo/', 'http://localhost/foo'],
            ['/foo
            ', 'http://localhost/bar/foo', 'http://localhost/foo'],

            ['foo', 'http://localhost/bar/foo/', 'http://localhost/bar/foo/foo'],
            ['foo', 'http://localhost/bar/foo', 'http://localhost/bar/foo'],
            ['images//logo.svg', 'https://example.org/shop/page', 'https://example.org/shop/images//logo.svg'],
            ['logo.svg', 'https://example.org/old/../shop/page', 'https://example.org/shop/logo.svg'],

            ['', 'http://localhost/bar/', 'http://localhost/bar/'],
            ['', 'http://localhost/bar#foo', 'http://localhost/bar'],
            ['', 'http://localhost/bar?a=b#foo', 'http://localhost/bar?a=b'],
            ['0', 'http://a/b/c/d;p?q', 'http://a/b/c/0'],
            [' 0 ', 'http://a/b/c/d;p?q', 'http://a/b/c/0'],
            ['#', 'http://localhost/bar/', 'http://localhost/bar/#'],
            ['#bar', 'http://localhost/bar?a=b', 'http://localhost/bar?a=b#bar'],
            ['#bar', 'http://localhost/bar/#foo', 'http://localhost/bar/#bar'],
            ['?a=b', 'http://localhost/bar#foo', 'http://localhost/bar?a=b'],
            ['?a=b', 'http://localhost/bar/', 'http://localhost/bar/?a=b'],
            ['?page=2', 'https://example.org/items?page=1#old', 'https://example.org/items?page=2'],
            ['?page=2#new', 'https://example.org/items?page=1#old', 'https://example.org/items?page=2#new'],
            ['#new', 'https://example.org/items?page=1#old', 'https://example.org/items?page=1#new'],
            ['?', 'https://example.org/items?page=1#old', 'https://example.org/items?'],

            ['http://login.foo.com/foo', 'http://localhost/bar/', 'http://login.foo.com/foo'],
            ['https://login.foo.com/foo', 'https://localhost/bar/', 'https://login.foo.com/foo'],
            ['mailto:foo@bar.com', 'http://localhost/foo', 'mailto:foo@bar.com'],

            // tests schema relative URL (issue #7169)
            ['//login.foo.com/foo', 'http://localhost/bar/', 'http://login.foo.com/foo'],
            ['//login.foo.com/foo', 'https://localhost/bar/', 'https://login.foo.com/foo'],
            ['//', 'https://localhost/bar/', '//'],
            ['//?q=1', 'https://localhost/bar/', '//?q=1'],

            ['?foo=2', 'http://localhost?foo=1', 'http://localhost?foo=2'],
            ['?foo=2', 'http://localhost/?foo=1', 'http://localhost/?foo=2'],
            ['?foo=2', 'http://localhost/bar?foo=1', 'http://localhost/bar?foo=2'],
            ['?foo=2', 'http://localhost/bar/?foo=1', 'http://localhost/bar/?foo=2'],
            ['?bar=2', 'http://localhost?foo=1', 'http://localhost?bar=2'],

            ['foo', 'http://login.foo.com/bar/baz?/query/string', 'http://login.foo.com/bar/foo'],

            ['.', 'http://localhost/foo/bar/baz', 'http://localhost/foo/bar/'],
            ['./', 'http://localhost/foo/bar/baz', 'http://localhost/foo/bar/'],
            ['./foo', 'http://localhost/foo/bar/baz', 'http://localhost/foo/bar/foo'],
            ['..', 'http://localhost/foo/bar/baz', 'http://localhost/foo/'],
            ['../', 'http://localhost/foo/bar/baz', 'http://localhost/foo/'],
            ['../foo', 'http://localhost/foo/bar/baz', 'http://localhost/foo/foo'],
            ['../..', 'http://localhost/foo/bar/baz', 'http://localhost/'],
            ['../../', 'http://localhost/foo/bar/baz', 'http://localhost/'],
            ['../../foo', 'http://localhost/foo/bar/baz', 'http://localhost/foo'],
            ['../../foo', 'http://localhost/bar/foo/', 'http://localhost/foo'],
            ['../bar/../../foo', 'http://localhost/bar/foo/', 'http://localhost/foo'],
            ['../bar/./../../foo', 'http://localhost/bar/foo/', 'http://localhost/foo'],
            ['../../', 'http://localhost/', 'http://localhost/'],
            ['../../', 'http://localhost', 'http://localhost/'],
            ['a%2Fb/../file', 'https://example.org/base/', 'https://example.org/base/file'],
            ['../file', 'https://example.org/base/a%2Fb/', 'https://example.org/base/file'],

            ['/foo', 'http://localhost?bar=1', 'http://localhost/foo'],
            ['/foo', 'http://localhost#bar', 'http://localhost/foo'],
            ['/a//b?lang=en#top', 'https://example.org:8443/path?old=1#old', 'https://example.org:8443/a//b?lang=en#top'],
            ['/a/../b?lang=en#top', 'https://example.org/path', 'https://example.org/b?lang=en#top'],
            ['/foo', 'file:///', 'file:///foo'],
            ['/foo', 'file:///bar/baz', 'file:///foo'],
            ['foo', 'file:///', 'file:///foo'],
            ['foo', 'file:///bar/baz', 'file:///bar/foo'],

            ['foo', 'http://localhost?bar=1', 'http://localhost/foo'],
            ['foo', 'http://localhost#bar', 'http://localhost/foo'],

            ['http://', 'http://localhost', 'http://'],
            ['/foo:123', 'http://localhost', 'http://localhost/foo:123'],
            ['foo:123', 'http://localhost/', 'foo:123'],
            ['foo/bar:1/baz', 'http://localhost/', 'http://localhost/foo/bar:1/baz'],
            ['/foo/bar:123/baz', 'http://localhost/', 'http://localhost/foo/bar:123/baz'],
            ['/foo:65536/bar', 'http://localhost/', 'http://localhost/foo:65536/bar'],
            ['foo/bar:65536/baz', 'http://localhost/', 'http://localhost/foo/bar:65536/baz'],
            ['bar', 'http://localhost/foo/bar:123/baz', 'http://localhost/foo/bar:123/bar'],
            ['foo:123/bar', 'http://localhost/', 'foo:123/bar'],
            ['1foo:bar', 'http://localhost/', 'http://localhost/1foo:bar'],

            ['/./g', 'http://a/b/c/d;p?q', 'http://a/g'],
            ['/../g', 'http://a/b/c/d;p?q', 'http://a/g'],
            ['/..//g', 'http://a/b/c/d;p?q', 'http://a//g'],
            ['../../..//g', 'http://a/b/c/d;p?q', 'http://a//g'],
            ['g.', 'http://a/b/c/d;p?q', 'http://a/b/c/g.'],
            ['g..', 'http://a/b/c/d;p?q', 'http://a/b/c/g..'],
            ['g?y/./x', 'http://a/b/c/d;p?q', 'http://a/b/c/g?y/./x'],
            ['g?y/../x', 'http://a/b/c/d;p?q', 'http://a/b/c/g?y/../x'],
            ['g#s/./x', 'http://a/b/c/d;p?q', 'http://a/b/c/g#s/./x'],
            ['g#s/../x', 'http://a/b/c/d;p?q', 'http://a/b/c/g#s/../x'],
            ['download?file=docs/../readme.txt', 'http://localhost/foo/bar', 'http://localhost/foo/download?file=docs/../readme.txt'],

            ['foo', "http://localhost/bar/baz\n", 'http://localhost/bar/foo'],
            ['/foo', "http://localhost/bar\n", 'http://localhost/foo'],
            ['//login.foo.com/foo', "http://localhost/bar\n", 'http://login.foo.com/foo'],
        ];
    }
}
