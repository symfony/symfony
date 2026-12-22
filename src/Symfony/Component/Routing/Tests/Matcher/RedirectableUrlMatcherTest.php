<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests\Matcher;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class RedirectableUrlMatcherTest extends UrlMatcherTest
{
    public function testMissingTrailingSlash()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/'));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->willReturn([]);
        $matcher->match('/foo');
    }

    public function testExtraTrailingSlash()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo'));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->willReturn([]);
        $matcher->match('/foo/');
    }

    public function testRedirectWhenNoSlashForNonSafeMethod()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/'));

        $context = new RequestContext();
        $context->setMethod('POST');
        $matcher = $this->getUrlMatcher($coll, $context);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/foo');
    }

    public function testSchemeRedirectRedirectsToFirstScheme()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', ['FTP', 'HTTPS']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher
            ->expects($this->once())
            ->method('redirect')
            ->with('/foo', 'foo', 'ftp')
            ->willReturn(['_route' => 'foo'])
        ;
        $matcher->match('/foo');
    }

    public function testNoSchemaRedirectIfOneOfMultipleSchemesMatches()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', ['https', 'http']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher
            ->expects($this->never())
            ->method('redirect');
        $matcher->match('/foo');
    }

    public function testSchemeRedirectWithParams()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/{bar}', [], [], [], '', ['https']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher
            ->expects($this->once())
            ->method('redirect')
            ->with('/foo/baz', 'foo', 'https')
            ->willReturn(['redirect' => 'value'])
        ;
        $this->assertEquals(['_scheme_redirect' => true, '_route' => 'foo', 'bar' => 'baz', 'redirect' => 'value'], $matcher->match('/foo/baz'));
    }

    public function testSchemeRedirectForRoot()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/', [], [], [], '', ['https']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher
            ->expects($this->once())
            ->method('redirect')
            ->with('/', 'foo', 'https')
            ->willReturn(['redirect' => 'value']);
        $this->assertEquals(['_scheme_redirect' => true, '_route' => 'foo', 'redirect' => 'value'], $matcher->match('/'));
    }

    public function testSlashRedirectWithParams()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/{bar}/'));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher
            ->expects($this->once())
            ->method('redirect')
            ->with('/foo/baz/', 'foo', null)
            ->willReturn(['redirect' => 'value'])
        ;
        $this->assertEquals(['_route' => 'foo', 'bar' => 'baz', 'redirect' => 'value'], $matcher->match('/foo/baz'));
    }

    public function testRedirectPreservesUrlEncoding()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo:bar/'));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->with('/foo%3Abar/')->willReturn([]);
        $matcher->match('/foo%3Abar');
    }

    #[DataProvider('provideLeadingDoubleSlash')]
    public function testSlashRedirectEncodesLeadingDoubleSlash(string $pathinfo, string $redirectPath)
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/{path}/edit/', [], ['path' => '.+']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->with($redirectPath.'/', 'foo')->willReturn([]);
        $matcher->match($pathinfo);
    }

    #[DataProvider('provideLeadingDoubleSlash')]
    public function testSchemeRedirectEncodesLeadingDoubleSlash(string $pathinfo, string $redirectPath)
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/{path}/edit', [], ['path' => '.+'], [], '', ['https']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->with($redirectPath, 'foo', 'https')->willReturn([]);
        $matcher->match($pathinfo);
    }

    public static function provideLeadingDoubleSlash(): iterable
    {
        yield ['//evil.example/edit', '/%2Fevil.example/edit'];
        yield ['///evil.example/edit', '/%2F/evil.example/edit'];
        yield ['/\\evil.example/edit', '/%5Cevil.example/edit'];
        yield ["/\t/evil.example/edit", "/\t%2Fevil.example/edit"];
        yield ["/\r\n\\evil.example/edit", "/\r\n%5Cevil.example/edit"];
    }

    public function testSchemeRequirement()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', ['https']));
        $matcher = $this->getUrlMatcher($coll, new RequestContext(), true);
        $matcher->expects($this->once())->method('redirect')->with('/foo', 'foo', 'https')->willReturn([]);
        $this->assertSame(['_scheme_redirect' => true, '_route' => 'foo'], $matcher->match('/foo'));
    }

    public function testFallbackPage()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/'));
        $coll->add('bar', new Route('/{name}'));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->with('/foo/', 'foo')->willReturn(['_route' => 'foo']);
        $this->assertSame(['_route' => 'foo'], $matcher->match('/foo'));

        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo'));
        $coll->add('bar', new Route('/{name}/'));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->with('/foo', 'foo')->willReturn(['_route' => 'foo']);
        $this->assertSame(['_route' => 'foo'], $matcher->match('/foo/'));
    }

    public function testMissingTrailingSlashAndScheme()
    {
        $coll = new RouteCollection();
        $coll->add('foo', (new Route('/foo/'))->setSchemes(['https']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->with('/foo/', 'foo', 'https')->willReturn([]);
        $matcher->match('/foo');
    }

    public function testExtraTrailingSlashForHeadOnlyRoute()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', [], ['HEAD']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'HEAD'), true);
        $matcher->expects($this->once())->method('redirect')->with('/foo', 'foo')->willReturn([]);
        $this->assertSame(['_route' => 'foo'], $matcher->match('/foo/'));
    }

    public function testMissingTrailingSlashAndSchemeWhenBothVariantsExist()
    {
        $coll = new RouteCollection();
        $coll->add('a', (new Route('/foo/'))->setSchemes(['https']));
        $coll->add('b', new Route('/foo'));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->exactly(2))->method('redirect')->with('/foo/', 'a', 'https')->willReturn([]);
        $this->assertSame(['_scheme_redirect' => true, '_route' => 'a'], $matcher->match('/foo'));
        $this->assertSame(['_scheme_redirect' => true, '_route' => 'a'], $matcher->match('/foo/'));

        $coll = new RouteCollection();
        $coll->add('a', (new Route('/foo/{bar}/'))->setSchemes(['https']));
        $coll->add('b', new Route('/foo/{bar}'));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->exactly(2))->method('redirect')->with('/foo/baz/', 'a', 'https')->willReturn([]);
        $this->assertEquals(['_scheme_redirect' => true, '_route' => 'a', 'bar' => 'baz'], $matcher->match('/foo/baz'));
        $this->assertEquals(['_scheme_redirect' => true, '_route' => 'a', 'bar' => 'baz'], $matcher->match('/foo/baz/'));
    }

    public function testSlashAndVerbPrecedenceWithRedirection()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/api/customers/{customerId}/contactpersons', [], [], [], '', [], ['post']));
        $coll->add('b', new Route('/api/customers/{customerId}/contactpersons/', [], [], [], '', [], ['get']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $expected = [
            '_route' => 'b',
            'customerId' => '123',
        ];
        $this->assertEquals($expected, $matcher->match('/api/customers/123/contactpersons/'));

        $matcher->expects($this->once())->method('redirect')->with('/api/customers/123/contactpersons/')->willReturn([]);
        $this->assertEquals($expected, $matcher->match('/api/customers/123/contactpersons'));
    }

    public function testNonGreedyTrailingRequirement()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{a}', [], ['a' => '\d+']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->with('/123')->willReturn([]);

        $this->assertEquals(['_route' => 'a', 'a' => '123'], $matcher->match('/123/'));
    }

    public function testTrailingRequirementWithDefaultA()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/fr-fr/{a}', ['a' => 'aaa'], ['a' => '.+']));

        $matcher = $this->getUrlMatcher($coll, null, true);
        $matcher->expects($this->once())->method('redirect')->with('/fr-fr')->willReturn([]);

        $this->assertEquals(['_route' => 'a', 'a' => 'aaa'], $matcher->match('/fr-fr/'));
    }

    #[DataProvider('provideRedirectedRoutesWithQueryRequirements')]
    public function testRedirectsWhenTheQueryMatches(Route $route)
    {
        $coll = new RouteCollection();
        $coll->add('products', $route);

        $matcher = $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=products'), true);
        $matcher->expects($this->once())->method('redirect')->willReturn([]);
        $matcher->match('/products');
    }

    #[DataProvider('provideRedirectedRoutesWithQueryRequirements')]
    public function testDoesNotRedirectWhenTheQueryDoesNotMatch(Route $route)
    {
        $coll = new RouteCollection();
        $coll->add('products', $route);

        $matcher = $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=cart'), true);
        $matcher->expects($this->never())->method('redirect');

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/products');
    }

    public static function provideRedirectedRoutesWithQueryRequirements(): iterable
    {
        yield 'to the trailing slash' => [new Route('/products/', [], ['_query' => ['page' => 'products']])];
        yield 'to the trailing slash of a dynamic route' => [new Route('/{name}/', [], ['_query' => ['page' => 'products']])];
        yield 'to the scheme' => [new Route('/products', [], ['_query' => ['page' => 'products']], schemes: 'https')];
    }

    protected function getUrlMatcher(RouteCollection $routes, ?RequestContext $context = null, bool $mock = false)
    {
        if (!$mock) {
            return new class($routes, $context ?? new RequestContext()) extends RedirectableUrlMatcher {
                public function redirect(string $path, string $route, ?string $scheme = null): array
                {
                    return [];
                }
            };
        }

        return $this->getMockBuilder(RedirectableUrlMatcher::class)
            ->setConstructorArgs([$routes, $context ?? new RequestContext()])
            ->onlyMethods(['redirect'])
            ->getMock();
    }
}
