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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\NoConfigurationException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

class UrlMatcherTest extends TestCase
{
    public function testZero()
    {
        $coll = new RouteCollection();
        $coll->add('index', new Route('/'));

        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('0');
    }

    public function testNoMethodSoAllowed()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo'));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertIsArray($matcher->match('/foo'));
    }

    public function testMethodNotAllowed()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', [], ['post']));

        $matcher = $this->getUrlMatcher($coll);

        try {
            $matcher->match('/foo');
            $this->fail();
        } catch (MethodNotAllowedException $e) {
            $this->assertEquals(['POST'], $e->getAllowedMethods());
        }
    }

    public function testMatchRequestHonorsTheRequestsMethodOverTheStaticContext()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', [], ['GET']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'POST'));

        $this->assertSame(
            ['_route' => 'foo'],
            $matcher->matchRequest(Request::create('/foo', 'GET'))
        );
    }

    public function testMatchRequestRestoresTheContextAfterwards()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', [], ['GET']));

        $originalContext = new RequestContext('', 'POST', 'example.com');
        $matcher = $this->getUrlMatcher($coll, $originalContext);
        $matcher->matchRequest(Request::create('https://other.example/foo', 'GET'));

        $this->assertSame('POST', $originalContext->getMethod());
        $this->assertSame('example.com', $originalContext->getHost());
        $this->assertSame($originalContext, $matcher->getContext());
    }

    public function testMethodNotAllowedOnRoot()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/', [], [], [], '', [], ['GET']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'POST'));

        try {
            $matcher->match('/');
            $this->fail();
        } catch (MethodNotAllowedException $e) {
            $this->assertEquals(['GET'], $e->getAllowedMethods());
        }
    }

    public function testHeadAllowedWhenRequirementContainsGet()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', [], ['get']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'head'));
        $this->assertIsArray($matcher->match('/foo'));
    }

    public function testHeadAllowedWhenRequirementContainsHead()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', [], ['head']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'head'));
        $this->assertSame(['_route' => 'foo'], $matcher->match('/foo'));

        $matcher = $this->getUrlMatcher($coll);

        try {
            $matcher->match('/foo');
            $this->fail();
        } catch (MethodNotAllowedException $e) {
            $this->assertSame(['HEAD'], $e->getAllowedMethods());
        }
    }

    public function testMethodNotAllowedAggregatesAllowedMethods()
    {
        $coll = new RouteCollection();
        $coll->add('foo1', new Route('/foo', [], [], [], '', [], ['post']));
        $coll->add('foo2', new Route('/foo', [], [], [], '', [], ['put', 'delete']));

        $matcher = $this->getUrlMatcher($coll);

        try {
            $matcher->match('/foo');
            $this->fail();
        } catch (MethodNotAllowedException $e) {
            $this->assertEquals(['POST', 'PUT', 'DELETE'], $e->getAllowedMethods());
        }
    }

    public function testPatternMatchAndParameterReturn()
    {
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/foo/{bar}'));
        $matcher = $this->getUrlMatcher($collection);
        try {
            $matcher->match('/no-match');
            $this->fail();
        } catch (ResourceNotFoundException $e) {
        }

        $this->assertEquals(['_route' => 'foo', 'bar' => 'baz'], $matcher->match('/foo/baz'));
    }

    public function testDefaultsAreMerged()
    {
        // test that defaults are merged
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/foo/{bar}', ['def' => 'test']));
        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'foo', 'bar' => 'baz', 'def' => 'test'], $matcher->match('/foo/baz'));
    }

    public function testMethodIsIgnoredIfNoMethodGiven()
    {
        // test that route "method" is ignored if no method is given in the context
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/foo', [], [], [], '', [], ['get', 'head']));
        $matcher = $this->getUrlMatcher($collection);
        $this->assertIsArray($matcher->match('/foo'));

        // route does not match with POST method context
        $matcher = $this->getUrlMatcher($collection, new RequestContext('', 'post'));
        try {
            $matcher->match('/foo');
            $this->fail();
        } catch (MethodNotAllowedException $e) {
        }

        // route does match with GET or HEAD method context
        $matcher = $this->getUrlMatcher($collection);
        $this->assertIsArray($matcher->match('/foo'));
        $matcher = $this->getUrlMatcher($collection, new RequestContext('', 'head'));
        $this->assertIsArray($matcher->match('/foo'));
    }

    public function testRouteWithOptionalVariableAsFirstSegment()
    {
        $collection = new RouteCollection();
        $collection->add('bar', new Route('/{bar}/foo', ['bar' => 'bar'], ['bar' => 'foo|bar']));
        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'bar', 'bar' => 'bar'], $matcher->match('/bar/foo'));
        $this->assertEquals(['_route' => 'bar', 'bar' => 'foo'], $matcher->match('/foo/foo'));

        $collection = new RouteCollection();
        $collection->add('bar', new Route('/{bar}', ['bar' => 'bar'], ['bar' => 'foo|bar']));
        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'bar', 'bar' => 'foo'], $matcher->match('/foo'));
        $this->assertEquals(['_route' => 'bar', 'bar' => 'bar'], $matcher->match('/'));
    }

    public function testRouteWithOnlyOptionalVariables()
    {
        $collection = new RouteCollection();
        $collection->add('bar', new Route('/{foo}/{bar}', ['foo' => 'foo', 'bar' => 'bar'], []));
        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'bar', 'foo' => 'foo', 'bar' => 'bar'], $matcher->match('/'));
        $this->assertEquals(['_route' => 'bar', 'foo' => 'a', 'bar' => 'bar'], $matcher->match('/a'));
        $this->assertEquals(['_route' => 'bar', 'foo' => 'a', 'bar' => 'b'], $matcher->match('/a/b'));

        $collection = new RouteCollection();
        $collection->add('bar', new Route('/{foo}/{bar}/{baz}', ['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'], []));
        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'bar', 'foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'], $matcher->match('/'));
        $this->assertEquals(['_route' => 'bar', 'foo' => 'a', 'bar' => 'bar', 'baz' => 'baz'], $matcher->match('/a'));
        $this->assertEquals(['_route' => 'bar', 'foo' => 'a', 'bar' => 'b', 'baz' => 'baz'], $matcher->match('/a/b'));
        $this->assertEquals(['_route' => 'bar', 'foo' => 'a', 'bar' => 'b', 'baz' => 'c'], $matcher->match('/a/b/c'));
    }

    #[DataProvider('providePathsSkippingTheFirstOptionalVariable')]
    public function testRouteWithOnlyOptionalVariablesCannotSkipTheFirstOne(string $path, array $defaults, string $pathinfo)
    {
        $collection = new RouteCollection();
        $collection->add('bar', new Route($path, $defaults, ['foo' => 'a|foo']));
        $matcher = $this->getUrlMatcher($collection);

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match($pathinfo);
    }

    public static function providePathsSkippingTheFirstOptionalVariable(): iterable
    {
        yield ['/{foo}/{bar}', ['foo' => 'foo', 'bar' => 'bar'], '//b'];
        yield ['/{foo}/{bar}/{baz}', ['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'], '//b'];
        yield ['/{foo}/{bar}/{baz}', ['foo' => 'foo', 'bar' => 'bar', 'baz' => 'baz'], '//b/c'];
        yield ['/{foo}.{_format}', ['foo' => 'foo', '_format' => 'html'], '/.json'];
    }

    public function testMatchWithPrefixes()
    {
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/{foo}'));
        $collection->addPrefix('/b');
        $collection->addPrefix('/a');

        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'foo', 'foo' => 'foo'], $matcher->match('/a/b/foo'));
    }

    public function testMatchWithDynamicPrefix()
    {
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/{foo}'));
        $collection->addPrefix('/b');
        $collection->addPrefix('/{_locale}');

        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_locale' => 'fr', '_route' => 'foo', 'foo' => 'foo'], $matcher->match('/fr/b/foo'));
    }

    public function testMatchSpecialRouteName()
    {
        $collection = new RouteCollection();
        $collection->add('$péß^a|', new Route('/bar'));

        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => '$péß^a|'], $matcher->match('/bar'));
    }

    public function testMatchImportantVariable()
    {
        $collection = new RouteCollection();
        $collection->add('index', new Route('/index.{!_format}', ['_format' => 'xml']));

        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'index', '_format' => 'xml'], $matcher->match('/index.xml'));
    }

    public function testShortPathDoesNotMatchImportantVariable()
    {
        $collection = new RouteCollection();
        $collection->add('index', new Route('/index.{!_format}', ['_format' => 'xml']));

        $matcher = $this->getUrlMatcher($collection);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/index');
    }

    public function testLocalizedRouteWithImportantLocaleOnlyMatchesItsLocale()
    {
        $collection = new RouteCollection();
        $collection->add('admin.en', new Route('/{!_locale}/admin', ['_locale' => 'en', '_canonical_route' => 'admin'], ['_locale' => 'en']));
        $collection->add('admin.fr', new Route('/{!_locale}/administration', ['_locale' => 'fr', '_canonical_route' => 'admin'], ['_locale' => 'fr']));

        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'admin', '_locale' => 'en'], $matcher->match('/en/admin'));
        $this->assertEquals(['_route' => 'admin', '_locale' => 'fr'], $matcher->match('/fr/administration'));

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/zz/admin');
    }

    public function testTrailingEncodedNewlineIsNotOverlooked()
    {
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/foo'));

        $matcher = $this->getUrlMatcher($collection);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/foo%0a');
    }

    public function testMatchNonAlpha()
    {
        $collection = new RouteCollection();
        $chars = '!"$%éà &\'()*+,./:;<=>@ABCDEFGHIJKLMNOPQRSTUVWXYZ\\[]^_`abcdefghijklmnopqrstuvwxyz{|}~-';
        $collection->add('foo', new Route('/{foo}/bar', [], ['foo' => '['.preg_quote($chars).']+'], ['utf8' => true]));

        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'foo', 'foo' => $chars], $matcher->match('/'.rawurlencode($chars).'/bar'));
        $this->assertEquals(['_route' => 'foo', 'foo' => $chars], $matcher->match('/'.strtr($chars, ['%' => '%25']).'/bar'));
    }

    public function testMatchWithDotMetacharacterInRequirements()
    {
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/{foo}/bar', [], ['foo' => '.+']));

        $matcher = $this->getUrlMatcher($collection);
        $this->assertEquals(['_route' => 'foo', 'foo' => "\n"], $matcher->match('/'.urlencode("\n").'/bar'), 'linefeed character is matched');
    }

    public function testMatchOverriddenRoute()
    {
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/foo'));

        $collection1 = new RouteCollection();
        $collection1->add('foo', new Route('/foo1'));

        $collection->addCollection($collection1);

        $matcher = $this->getUrlMatcher($collection);

        $this->assertEquals(['_route' => 'foo'], $matcher->match('/foo1'));
        $this->expectException(ResourceNotFoundException::class);
        $this->assertEquals([], $matcher->match('/foo'));
    }

    public function testMatchRegression()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/{foo}'));
        $coll->add('bar', new Route('/foo/bar/{foo}'));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['foo' => 'bar', '_route' => 'bar'], $matcher->match('/foo/bar/bar'));

        $collection = new RouteCollection();
        $collection->add('foo', new Route('/{bar}'));
        $matcher = $this->getUrlMatcher($collection);
        try {
            $matcher->match('/');
            $this->fail();
        } catch (ResourceNotFoundException $e) {
        }
    }

    public function testMultipleParams()
    {
        $coll = new RouteCollection();
        $coll->add('foo1', new Route('/foo/{a}/{b}'));
        $coll->add('foo2', new Route('/foo/{a}/test/test/{b}'));
        $coll->add('foo3', new Route('/foo/{a}/{b}/{c}/{d}'));

        $route = $this->getUrlMatcher($coll)->match('/foo/test/test/test/bar')['_route'];

        $this->assertEquals('foo2', $route);
    }

    public function testDefaultRequirementForOptionalVariables()
    {
        $coll = new RouteCollection();
        $coll->add('test', new Route('/{page}.{_format}', ['page' => 'index', '_format' => 'html']));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['page' => 'my-page', '_format' => 'xml', '_route' => 'test'], $matcher->match('/my-page.xml'));
    }

    public function testMatchingIsEager()
    {
        $coll = new RouteCollection();
        $coll->add('test', new Route('/{foo}-{bar}-', [], ['foo' => '.+', 'bar' => '.+']));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['foo' => 'text1-text2-text3', 'bar' => 'text4', '_route' => 'test'], $matcher->match('/text1-text2-text3-text4-'));
    }

    public function testAdjacentVariables()
    {
        $coll = new RouteCollection();
        $coll->add('test', new Route('/{w}{x}{y}{z}.{_format}', ['z' => 'default-z', '_format' => 'html'], ['y' => 'y|Y']));

        $matcher = $this->getUrlMatcher($coll);
        // 'w' eagerly matches as much as possible and the other variables match the remaining chars.
        // This also shows that the variables w-z must all exclude the separating char (the dot '.' in this case) by default requirement.
        // Otherwise they would also consume '.xml' and _format would never match as it's an optional variable.
        $this->assertEquals(['w' => 'wwwww', 'x' => 'x', 'y' => 'Y', 'z' => 'Z', '_format' => 'xml', '_route' => 'test'], $matcher->match('/wwwwwxYZ.xml'));
        // As 'y' has custom requirement and can only be of value 'y|Y', it will leave  'ZZZ' to variable z.
        // So with carefully chosen requirements adjacent variables, can be useful.
        $this->assertEquals(['w' => 'wwwww', 'x' => 'x', 'y' => 'y', 'z' => 'ZZZ', '_format' => 'html', '_route' => 'test'], $matcher->match('/wwwwwxyZZZ'));
        // z and _format are optional.
        $this->assertEquals(['w' => 'wwwww', 'x' => 'x', 'y' => 'y', 'z' => 'default-z', '_format' => 'html', '_route' => 'test'], $matcher->match('/wwwwwxy'));

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/wxy.html');
    }

    public function testOptionalVariableWithNoRealSeparator()
    {
        $coll = new RouteCollection();
        $coll->add('test', new Route('/get{what}', ['what' => 'All']));
        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['what' => 'All', '_route' => 'test'], $matcher->match('/get'));
        $this->assertEquals(['what' => 'Sites', '_route' => 'test'], $matcher->match('/getSites'));

        // Usually the character in front of an optional parameter can be left out, e.g. with pattern '/get/{what}' just '/get' would match.
        // But here the 't' in 'get' is not a separating character, so it makes no sense to match without it.
        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/ge');
    }

    public function testRequiredVariableWithNoRealSeparator()
    {
        $coll = new RouteCollection();
        $coll->add('test', new Route('/get{what}Suffix'));
        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['what' => 'Sites', '_route' => 'test'], $matcher->match('/getSitesSuffix'));
    }

    public function testDefaultRequirementOfVariable()
    {
        $coll = new RouteCollection();
        $coll->add('test', new Route('/{page}.{_format}'));
        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['page' => 'index', '_format' => 'mobile.html', '_route' => 'test'], $matcher->match('/index.mobile.html'));
    }

    public function testDefaultRequirementOfVariableDisallowsSlash()
    {
        $coll = new RouteCollection();
        $coll->add('test', new Route('/{page}.{_format}'));
        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/index.sl/ash');
    }

    public function testDefaultRequirementOfVariableDisallowsNextSeparator()
    {
        $coll = new RouteCollection();
        $coll->add('test', new Route('/{page}.{_format}', [], ['_format' => 'html|xml']));
        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/do.t.html');
    }

    #[DataProvider('provideDotSegments')]
    public function testDotSegmentsDoNotMatch(string $pathinfo)
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/{path}', [], ['path' => '.+']));
        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match($pathinfo);
    }

    public static function provideDotSegments(): iterable
    {
        yield ['/foo/../bar'];
        yield ['/foo/./bar'];
        yield ['/foo/..'];
        yield ['/foo/.'];
        yield ['/foo/../'];
        yield ['/../foo'];
        yield ['/..'];
        yield ['/.'];
        yield ['/foo/%2E%2E/bar'];
        yield ['/foo/%2e/bar'];
        yield ['/foo%2F..%2Fbar'];
    }

    #[DataProvider('provideDotsThatAreNotDotSegments')]
    public function testDotsThatAreNotDotSegmentsMatch(string $pathinfo, string $path)
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/{path}', [], ['path' => '.+']));
        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'foo', 'path' => $path], $matcher->match($pathinfo));
    }

    public static function provideDotsThatAreNotDotSegments(): iterable
    {
        yield ['/.well-known/foo', '.well-known/foo'];
        yield ['/foo/...', 'foo/...'];
        yield ['/foo/..bar', 'foo/..bar'];
        yield ['/foo/bar.', 'foo/bar.'];
        yield ['/foo/%252E%252E/bar', 'foo/%2E%2E/bar'];
    }

    public function testMissingTrailingSlash()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/'));

        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/foo');
    }

    public function testExtraTrailingSlash()
    {
        $this->expectException(ResourceNotFoundException::class);
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo'));

        $matcher = $this->getUrlMatcher($coll);
        $matcher->match('/foo/');
    }

    public function testMissingTrailingSlashForNonSafeMethod()
    {
        $this->expectException(ResourceNotFoundException::class);
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/'));

        $context = new RequestContext();
        $context->setMethod('POST');
        $matcher = $this->getUrlMatcher($coll, $context);
        $matcher->match('/foo');
    }

    public function testExtraTrailingSlashForNonSafeMethod()
    {
        $this->expectException(ResourceNotFoundException::class);
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo'));

        $context = new RequestContext();
        $context->setMethod('POST');
        $matcher = $this->getUrlMatcher($coll, $context);
        $matcher->match('/foo/');
    }

    public function testMoreThanOneTrailingSlash()
    {
        $this->expectException(ResourceNotFoundException::class);
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/'));

        $matcher = $this->getUrlMatcher($coll);
        $matcher->match('/foo//');
    }

    public function testMoreThanOneTrailingSlashWithCatchAllRoute()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/'));
        $coll->add('b', new Route('/login'));
        $coll->add('c', new Route('/admin/'));
        $coll->add('d', new Route('/blog/{slug}/'));
        $coll->add('e', new Route('/{path}', [], ['path' => '.*']));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'e', 'path' => '/'], $matcher->match('//'));
        $this->assertEquals(['_route' => 'e', 'path' => 'login//'], $matcher->match('/login//'));
        $this->assertEquals(['_route' => 'e', 'path' => 'admin//'], $matcher->match('/admin//'));
        $this->assertEquals(['_route' => 'e', 'path' => 'admin///'], $matcher->match('/admin///'));
        $this->assertEquals(['_route' => 'e', 'path' => 'blog/foo//'], $matcher->match('/blog/foo//'));
    }

    public function testMoreThanOneTrailingSlashWithRootRouteAfterCatchAllRoute()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{path}', [], ['path' => '.*'], [], '', [], ['POST']));
        $coll->add('b', new Route('/'));

        $matcher = $this->getUrlMatcher($coll);

        try {
            $matcher->match('//');
            $this->fail();
        } catch (MethodNotAllowedException $e) {
            $this->assertSame(['POST'], $e->getAllowedMethods());
        }
    }

    public function testSchemeRequirement()
    {
        $this->expectException(ResourceNotFoundException::class);
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', ['https']));
        $matcher = $this->getUrlMatcher($coll);
        $matcher->match('/foo');
    }

    public function testSchemeRequirementForNonSafeMethod()
    {
        $this->expectException(ResourceNotFoundException::class);
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', ['https']));

        $context = new RequestContext();
        $context->setMethod('POST');
        $matcher = $this->getUrlMatcher($coll, $context);
        $matcher->match('/foo');
    }

    public function testSamePathWithDifferentScheme()
    {
        $coll = new RouteCollection();
        $coll->add('https_route', new Route('/', [], [], [], '', ['https']));
        $coll->add('http_route', new Route('/', [], [], [], '', ['http']));
        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'http_route'], $matcher->match('/'));
    }

    public function testCondition()
    {
        $coll = new RouteCollection();
        $route = new Route('/foo');
        $route->setCondition('context.getMethod() == "POST"');
        $coll->add('foo', $route);
        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/foo');
    }

    public function testConstantCondition()
    {
        $coll = new RouteCollection();
        $route = new Route('/foo');
        $route->setCondition('context.getMethod() == constant("Symfony\\\\Component\\\\HttpFoundation\\\\Request::METHOD_GET")');
        $coll->add('foo', $route);

        $this->assertSame(['_route' => 'foo'], $this->getUrlMatcher($coll)->match('/foo'));
    }

    public function testZeroCondition()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', [], [], '0'));
        $coll->add('bar', new Route('/bar/{id}', [], [], [], '', [], [], '0'));
        $matcher = $this->getUrlMatcher($coll);

        try {
            $matcher->match('/foo');
            $this->fail('A static route whose condition is "0" must not match.');
        } catch (ResourceNotFoundException $e) {
        }

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/bar/1');
    }

    public function testZeroConditionNextToOtherConditions()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo', [], [], [], '', [], [], '0'));
        $coll->add('bar', new Route('/bar', [], [], [], '', [], [], '1'));
        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'bar'], $matcher->match('/bar'));

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/foo');
    }

    public function testRequestCondition()
    {
        $coll = new RouteCollection();
        $route = new Route('/foo/{bar}');
        $route->setCondition('request.getBaseUrl() == "/bar"');
        $coll->add('bar', $route);
        $route = new Route('/foo/{bar}');
        $route->setCondition('request.getBaseUrl() == "/sub/front.php" and request.getPathInfo() == "/foo/bar"');
        $coll->add('foo', $route);
        $matcher = $this->getUrlMatcher($coll, new RequestContext('/sub/front.php'));
        $this->assertEquals(['bar' => 'bar', '_route' => 'foo'], $matcher->match('/foo/bar'));
    }

    public function testRequestConditionSeesContextQueryString()
    {
        $coll = new RouteCollection();
        $route = new Route('/products');
        $route->setCondition('request.query.get("page") == "products"');
        $coll->add('products', $route);
        $context = new RequestContext();
        $context->setQueryString('sort=asc&page=products');
        $matcher = $this->getUrlMatcher($coll, $context);

        $this->assertEquals(['_route' => 'products'], $matcher->match('/products'));
    }

    public function testRouteParametersCondition()
    {
        $coll = new RouteCollection();
        $route = new Route('/foo');
        $route->setCondition("params['_route'] matches '/^s[a-z]+$/'");
        $coll->add('static', $route);
        $route = new Route('/bar');
        $route->setHost('en.example.com');
        $route->setCondition("params['_route'] matches '/^s[a-z\-]+$/'");
        $coll->add('static-with-host', $route);
        $route = new Route('/foo/{id}');
        $route->setCondition("params['id'] < 100");
        $coll->add('dynamic1', $route);
        $route = new Route('/foo/{id}');
        $route->setCondition("params['id'] > 100 and params['id'] < 1000");
        $coll->add('dynamic2', $route);
        $route = new Route('/bar/{id}/');
        $route->setCondition("params['id'] < 100");
        $coll->add('dynamic-with-slash', $route);
        $matcher = $this->getUrlMatcher($coll, new RequestContext('/sub/front.php', 'GET', 'en.example.com'));

        $this->assertEquals(['_route' => 'static'], $matcher->match('/foo'));
        $this->assertEquals(['_route' => 'static-with-host'], $matcher->match('/bar'));
        $this->assertEquals(['_route' => 'dynamic1', 'id' => '10'], $matcher->match('/foo/10'));
        $this->assertEquals(['_route' => 'dynamic2', 'id' => '200'], $matcher->match('/foo/200'));
        $this->assertEquals(['_route' => 'dynamic-with-slash', 'id' => '10'], $matcher->match('/bar/10/'));

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/foo/3000');
    }

    public function testDecodeOnce()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/{foo}'));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['foo' => 'bar%23', '_route' => 'foo'], $matcher->match('/foo/bar%2523'));
    }

    public function testCannotRelyOnPrefix()
    {
        $coll = new RouteCollection();

        $subColl = new RouteCollection();
        $subColl->add('bar', new Route('/bar'));
        $subColl->addPrefix('/prefix');
        // overwrite the pattern, so the prefix is not valid anymore for this route in the collection
        $subColl->get('bar')->setPath('/new');

        $coll->addCollection($subColl);

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'bar'], $matcher->match('/new'));
    }

    public function testWithHost()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/{foo}', [], [], [], '{locale}.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'en.example.com'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'foo', 'locale' => 'en'], $matcher->match('/foo/bar'));
    }

    public function testWithHostOnRouteCollection()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/{foo}'));
        $coll->add('bar', new Route('/bar/{foo}', [], [], [], '{locale}.example.net'));
        $coll->setHost('{locale}.example.com');

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'en.example.com'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'foo', 'locale' => 'en'], $matcher->match('/foo/bar'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'en.example.com'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'bar', 'locale' => 'en'], $matcher->match('/bar/bar'));
    }

    public function testVariationInTrailingSlashWithHosts()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/', [], [], [], 'foo.example.com'));
        $coll->add('bar', new Route('/foo', [], [], [], 'bar.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'foo.example.com'));
        $this->assertEquals(['_route' => 'foo'], $matcher->match('/foo/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'bar.example.com'));
        $this->assertEquals(['_route' => 'bar'], $matcher->match('/foo'));
    }

    public function testVariationInTrailingSlashWithHostsInReverse()
    {
        // The order should not matter
        $coll = new RouteCollection();
        $coll->add('bar', new Route('/foo', [], [], [], 'bar.example.com'));
        $coll->add('foo', new Route('/foo/', [], [], [], 'foo.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'foo.example.com'));
        $this->assertEquals(['_route' => 'foo'], $matcher->match('/foo/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'bar.example.com'));
        $this->assertEquals(['_route' => 'bar'], $matcher->match('/foo'));
    }

    public function testVariationInTrailingSlashWithHostsAndVariable()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/{foo}/', [], [], [], 'foo.example.com'));
        $coll->add('bar', new Route('/{foo}', [], [], [], 'bar.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'foo.example.com'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'foo'], $matcher->match('/bar/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'bar.example.com'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'bar'], $matcher->match('/bar'));
    }

    public function testVariationInTrailingSlashWithHostsAndVariableInReverse()
    {
        // The order should not matter
        $coll = new RouteCollection();
        $coll->add('bar', new Route('/{foo}', [], [], [], 'bar.example.com'));
        $coll->add('foo', new Route('/{foo}/', [], [], [], 'foo.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'foo.example.com'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'foo'], $matcher->match('/bar/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'bar.example.com'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'bar'], $matcher->match('/bar'));
    }

    public function testVariationInTrailingSlashWithMethods()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/', [], [], [], '', [], ['POST']));
        $coll->add('bar', new Route('/foo', [], [], [], '', [], ['GET']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'POST'));
        $this->assertEquals(['_route' => 'foo'], $matcher->match('/foo/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET'));
        $this->assertEquals(['_route' => 'bar'], $matcher->match('/foo'));
    }

    public function testVariationInTrailingSlashWithMethodsInReverse()
    {
        // The order should not matter
        $coll = new RouteCollection();
        $coll->add('bar', new Route('/foo', [], [], [], '', [], ['GET']));
        $coll->add('foo', new Route('/foo/', [], [], [], '', [], ['POST']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'POST'));
        $this->assertEquals(['_route' => 'foo'], $matcher->match('/foo/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET'));
        $this->assertEquals(['_route' => 'bar'], $matcher->match('/foo'));
    }

    public function testVariableVariationInTrailingSlashWithMethods()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/{foo}/', [], [], [], '', [], ['POST']));
        $coll->add('bar', new Route('/{foo}', [], [], [], '', [], ['GET']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'POST'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'foo'], $matcher->match('/bar/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'bar'], $matcher->match('/bar'));
    }

    public function testVariableVariationInTrailingSlashWithMethodsInReverse()
    {
        // The order should not matter
        $coll = new RouteCollection();
        $coll->add('bar', new Route('/{foo}', [], [], [], '', [], ['GET']));
        $coll->add('foo', new Route('/{foo}/', [], [], [], '', [], ['POST']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'POST'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'foo'], $matcher->match('/bar/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'bar'], $matcher->match('/bar'));
    }

    public function testMixOfStaticAndVariableVariationInTrailingSlashWithHosts()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/', [], [], [], 'foo.example.com'));
        $coll->add('bar', new Route('/{foo}', [], [], [], 'bar.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'foo.example.com'));
        $this->assertEquals(['_route' => 'foo'], $matcher->match('/foo/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'bar.example.com'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'bar'], $matcher->match('/bar'));
    }

    public function testMixOfStaticAndVariableVariationInTrailingSlashWithMethods()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/', [], [], [], '', [], ['POST']));
        $coll->add('bar', new Route('/{foo}', [], [], [], '', [], ['GET']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'POST'));
        $this->assertEquals(['_route' => 'foo'], $matcher->match('/foo/'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET'));
        $this->assertEquals(['foo' => 'bar', '_route' => 'bar'], $matcher->match('/bar'));
        $this->assertEquals(['foo' => 'foo', '_route' => 'bar'], $matcher->match('/foo'));
    }

    public function testWithOutHostHostDoesNotMatch()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/foo/{foo}', [], [], [], '{locale}.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'example.com'));

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/foo/bar');
    }

    public function testPathIsCaseSensitive()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/locale', [], ['locale' => 'EN|FR|DE']));

        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);

        $matcher->match('/en');
    }

    public function testHostIsCaseInsensitive()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/', [], ['locale' => 'EN|FR|DE'], [], '{locale}.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'en.example.com'));
        $this->assertEquals(['_route' => 'foo', 'locale' => 'en'], $matcher->match('/'));
    }

    public function testNoConfiguration()
    {
        $coll = new RouteCollection();

        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(NoConfigurationException::class);

        $matcher->match('/');
    }

    public function testNestedCollections()
    {
        $coll = new RouteCollection();

        $subColl = new RouteCollection();
        $subColl->add('a', new Route('/a'));
        $subColl->add('b', new Route('/b'));
        $subColl->add('c', new Route('/c'));
        $subColl->addPrefix('/p');
        $coll->addCollection($subColl);

        $coll->add('baz', new Route('/{baz}'));

        $subColl = new RouteCollection();
        $subColl->add('buz', new Route('/buz'));
        $subColl->addPrefix('/prefix');
        $coll->addCollection($subColl);

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'a'], $matcher->match('/p/a'));
        $this->assertEquals(['_route' => 'baz', 'baz' => 'p'], $matcher->match('/p'));
        $this->assertEquals(['_route' => 'buz'], $matcher->match('/prefix/buz'));
    }

    public function testSchemeAndMethodMismatch()
    {
        $coll = new RouteCollection();
        $coll->add('foo', new Route('/', [], [], [], null, ['https'], ['POST']));

        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);
        $this->expectExceptionMessage('No routes found for "/".');

        $matcher->match('/');
    }

    public function testSiblingRoutes()
    {
        $coll = new RouteCollection();
        $coll->add('a', (new Route('/a{a}'))->setMethods('POST'));
        $coll->add('b', (new Route('/a{a}'))->setMethods('PUT'));
        $coll->add('c', new Route('/a{a}'));
        $coll->add('d', (new Route('/b{a}'))->setCondition('false'));
        $coll->add('e', (new Route('/{b}{a}'))->setCondition('false'));
        $coll->add('f', (new Route('/{b}{a}'))->setRequirements(['b' => 'b']));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'c', 'a' => 'a'], $matcher->match('/aa'));
        $this->assertEquals(['_route' => 'f', 'b' => 'b', 'a' => 'a'], $matcher->match('/ba'));
    }

    public function testUnicodeRoute()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{a}', [], ['a' => '.'], ['utf8' => false]));
        $coll->add('b', new Route('/{a}', [], ['a' => '.'], ['utf8' => true]));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'b', 'a' => 'é'], $matcher->match('/é'));
    }

    public function testRequirementWithCapturingGroup()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{a}/{b}', [], ['a' => '(a|b)']));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'a', 'a' => 'a', 'b' => 'b'], $matcher->match('/a/b'));
    }

    public function testDotAllWithCatchAll()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{id}.html', [], ['id' => '.+']));
        $coll->add('b', new Route('/{all}', [], ['all' => '.+']));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'a', 'id' => 'foo/bar'], $matcher->match('/foo/bar.html'));
    }

    public function testHostPattern()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{app}/{action}/{unused}', [], [], [], '{host}'));

        $expected = [
            '_route' => 'a',
            'app' => 'an_app',
            'action' => 'an_action',
            'unused' => 'unused',
            'host' => 'foo',
        ];
        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'foo'));
        $this->assertEquals($expected, $matcher->match('/an_app/an_action/unused'));
    }

    public function testUtf8Prefix()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/é{foo}', [], [], ['utf8' => true]));
        $coll->add('b', new Route('/è{bar}', [], [], ['utf8' => true]));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals('a', $matcher->match('/éo')['_route']);
    }

    public function testUtf8AndMethodMatching()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/admin/api/list/{shortClassName}/{id}.{_format}', [], [], ['utf8' => true], '', [], ['PUT']));
        $coll->add('b', new Route('/admin/api/package.{_format}', [], [], [], '', [], ['POST']));
        $coll->add('c', new Route('/admin/api/package.{_format}', ['_format' => 'json'], [], [], '', [], ['GET']));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals('c', $matcher->match('/admin/api/package.json')['_route']);
    }

    public function testHostWithDot()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/foo', [], [], [], 'foo.example.com'));
        $coll->add('b', new Route('/bar/{baz}'));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals('b', $matcher->match('/bar/abc.123')['_route']);
    }

    public function testHostVariableMatchingDotsKeepsTheOrderOfRoutes()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{slug}', [], ['slug' => '\d+'], [], 'app.{sub}.{domain}'));
        $coll->add('b', new Route('/admin/report/{id}', [], ['domain' => '.+'], [], '{domain}'));
        $coll->add('c', new Route('/admin/{slug}/{id}', [], ['domain' => '.+'], [], '{tld}.{domain}'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app.example.com'));
        $this->assertSame('b', $matcher->match('/admin/report/1')['_route']);
    }

    #[DataProvider('provideHostsWithVariablesSharingTheirLabel')]
    public function testHostVariableSharingItsLabelKeepsTheOrderOfRoutes(string $firstHost, string $secondHost, string $thirdHost, string $host)
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/foo', [], [], [], $firstHost));
        $coll->add('b', new Route('/report/{id}', [], [], [], $secondHost));
        $coll->add('c', new Route('/report/{id}', [], [], [], $thirdHost));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', $host));
        $this->assertSame('b', $matcher->match('/report/1')['_route']);
    }

    public static function provideHostsWithVariablesSharingTheirLabel(): iterable
    {
        yield ['xyz-{sub}.example.com', '{sub}.example.com', 'app-{sub}.example.com', 'app-x.example.com'];
        yield ['{c}-{b}.example.com', '{b}.example.com', '{a}-{b}.example.com', 'x-y.example.com'];
        yield ['{c}x{b}', '{b}', '{a}x{b}', 'axb'];
        yield ['bpi{n}.example.com', '{n}.example.com', 'api{n}.example.com', 'api1.example.com'];
    }

    #[DataProvider('provideVariableLengthRequirements')]
    public function testVariableWithVariableLengthRequirementKeepsTheOrderOfRoutes(string $requirement)
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/media/{name}-original.jpg', [], ['name' => $requirement]));
        $coll->add('b', new Route('/media/{name}.jpg', [], ['name' => $requirement]));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', 'name' => 'photo'], $matcher->match('/media/photo-original.jpg'));
        $this->assertEquals(['_route' => 'b', 'name' => 'photo'], $matcher->match('/media/photo.jpg'));
    }

    public static function provideVariableLengthRequirements(): iterable
    {
        yield 'unbounded' => ['[a-z0-9-]+'];
        yield 'bounded' => ['[a-z0-9-]{1,64}'];
        yield 'bounded at the lookbehind limit' => ['[a-z0-9-]{1,255}'];
        yield 'bounded past the lookbehind limit' => ['[a-z0-9-]{1,300}'];
        yield 'alternation' => ['photo-original|photo'];
        yield 'optional group' => ['[a-z]{5}(?:-[a-z]{8})?'];
    }

    public function testVariableWithVariableLengthRequirementKeepsTheCompiledRegexpValid()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/m/{v}b', [], ['v' => '[ab-]{1,4}']));
        $coll->add('b', new Route('/m/{v}a', [], ['v' => '[ab-]{1,4}']));
        $coll->add('c', new Route('/m/{v}', [], ['v' => '[ab-]{1,4}']));
        $coll->add('d', new Route('/m/{v}/a', [], ['v' => '[ab-]+']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'b', 'v' => 'a'], $matcher->match('/m/aa'));
        $this->assertEquals(['_route' => 'a', 'v' => 'a'], $matcher->match('/m/ab'));
        $this->assertEquals(['_route' => 'c', 'v' => 'aa-'], $matcher->match('/m/aa-'));
    }

    public function testHostVariableDoesNotMatchThePath()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/admin/report/{id}', [], [], [], 'app.{domain}'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app.localhost'));
        $this->assertEquals(['_route' => 'a', 'domain' => 'localhost', 'id' => '1'], $matcher->match('/admin/report/1'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app'));

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/x./admin/report/1');
    }

    public function testHostVariableWithPermissiveRequirementDoesNotMatchThePath()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/admin/report/{id}', [], ['domain' => '.+'], [], 'app.{domain}'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app.example.com'));
        $this->assertEquals(['_route' => 'a', 'domain' => 'example.com', 'id' => '1'], $matcher->match('/admin/report/1'));

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/x./admin/report/1');
    }

    public function testHostVariableWithPermissiveRequirementMatchesTheHostOnly()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{path}', [], ['domain' => '.+', 'path' => '.+'], [], 'app.{domain}'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app.example.com'));
        $this->assertEquals(['_route' => 'a', 'domain' => 'example.com', 'path' => 'foo./bar'], $matcher->match('/foo./bar'));
    }

    public function testHostVariableWithNamedGroupInRequirementDoesNotMatchThePath()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/admin/report/{id}', [], ['domain' => '(?<name>.+)'], [], 'app.{domain}'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app.example.com'));
        $parameters = $matcher->match('/admin/report/1');
        $this->assertSame('a', $parameters['_route']);
        $this->assertSame('example.com', $parameters['domain']);

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/x./admin/report/1');
    }

    public function testStaticRouteWithHostVariableDoesNotMatchThePath()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/admin/report/{id}', [], [], [], 'app.{domain}', [], ['POST']));
        $coll->add('b', new Route('/admin/report/latest', [], [], [], 'app.{domain}'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app.localhost'));
        $this->assertEquals(['_route' => 'b', 'domain' => 'localhost'], $matcher->match('/admin/report/latest'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app'));

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/x./admin/report/latest');
    }

    public function testHostVariableNamedRouteDoesNotMatchThePath()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/admin/report/{id}', [], [], [], 'app.{_route}'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app.localhost'));
        $this->assertEquals(['_route' => 'a', 'id' => '1'], $matcher->match('/admin/report/1'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'app'));

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/x./admin/report/1');
    }

    public function testRouteVariableDoesNotReplaceTheRouteName()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/foo/{_route}/{bar}'));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'a', 'bar' => 'baz'], $matcher->match('/foo/abc/baz'));
    }

    public function testNamedGroupsInRequirements()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/admin/{section}/{id}', [], ['section' => '(?<s>[a-z]+)(?<!x)', 'id' => "(?'i'\\d+)"]));
        $coll->add('b', new Route('/report/{id}', [], ['id' => '(?P<i>\d+)', 'tenant' => '(?<t>[a-z]+)'], [], '{tenant}.example.com'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'acme.example.com'));
        $this->assertEquals(['_route' => 'a', 'section' => 'report', 'id' => '42'], $matcher->match('/admin/report/42'));
        $this->assertEquals(['_route' => 'b', 'tenant' => 'acme', 'id' => '42'], $matcher->match('/report/42'));
    }

    public function testVariableInHostAndPathTakesTheValueOfTheHost()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{tenant}/dashboard', [], [], [], '{tenant}.example.com'));
        $coll->add('b', new Route('/{tenant}/report/{id}', [], [], [], '{id}.{tenant}.example.org'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', 'acme.example.com'));
        $this->assertEquals(['_route' => 'a', 'tenant' => 'acme'], $matcher->match('/other/dashboard'));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'GET', '1.acme.example.org'));
        $this->assertEquals(['_route' => 'b', 'tenant' => 'acme', 'id' => '1'], $matcher->match('/other/report/2'));
    }

    public function testSlashVariant()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/foo/{bar}', [], ['bar' => '.*']));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals('a', $matcher->match('/foo/')['_route']);
    }

    public function testSlashVariant2()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/foo/{bär}/', [], ['bär' => '.*'], ['utf8' => true]));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertEquals(['_route' => 'a', 'bär' => 'bar'], $matcher->match('/foo/bar/'));
    }

    public function testSlashWithVerb()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{foo}', [], [], [], '', [], ['put', 'delete']));
        $coll->add('b', new Route('/bar/'));

        $matcher = $this->getUrlMatcher($coll);
        $this->assertSame(['_route' => 'b'], $matcher->match('/bar/'));

        $coll = new RouteCollection();
        $coll->add('a', new Route('/dav/{foo}', [], ['foo' => '.*'], [], '', [], ['GET', 'OPTIONS']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'OPTIONS'));
        $expected = [
            '_route' => 'a',
            'foo' => 'files/bar/',
        ];
        $this->assertEquals($expected, $matcher->match('/dav/files/bar/'));
    }

    public function testSlashAndVerbPrecedence()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/api/customers/{customerId}/contactpersons/', [], [], [], '', [], ['post']));
        $coll->add('b', new Route('/api/customers/{customerId}/contactpersons', [], [], [], '', [], ['get']));

        $matcher = $this->getUrlMatcher($coll);
        $expected = [
            '_route' => 'b',
            'customerId' => '123',
        ];
        $this->assertEquals($expected, $matcher->match('/api/customers/123/contactpersons'));

        $coll = new RouteCollection();
        $coll->add('a', new Route('/api/customers/{customerId}/contactpersons/', [], [], [], '', [], ['get']));
        $coll->add('b', new Route('/api/customers/{customerId}/contactpersons', [], [], [], '', [], ['post']));

        $matcher = $this->getUrlMatcher($coll, new RequestContext('', 'POST'));
        $expected = [
            '_route' => 'b',
            'customerId' => '123',
        ];
        $this->assertEquals($expected, $matcher->match('/api/customers/123/contactpersons'));
    }

    public function testGreedyTrailingRequirement()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{a}', [], ['a' => '.+']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', 'a' => 'foo'], $matcher->match('/foo'));
        $this->assertEquals(['_route' => 'a', 'a' => 'foo/'], $matcher->match('/foo/'));
    }

    public function testGreedyTrailingRequirementAfterNamedGroup()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{a}/{b}', [], ['a' => '(?P<c>[a-z]+)', 'b' => '.+']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', 'a' => 'foo', 'b' => 'bar/'], $matcher->match('/foo/bar/'));
    }

    public function testTrailingRequirementWithDefault()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/fr-fr/{a}', ['a' => 'aaa'], ['a' => '.+']));
        $coll->add('b', new Route('/en-en/{b}', ['b' => 'bbb'], ['b' => '.*']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', 'a' => 'aaa'], $matcher->match('/fr-fr'));
        $this->assertEquals(['_route' => 'a', 'a' => 'AAA'], $matcher->match('/fr-fr/AAA'));
        $this->assertEquals(['_route' => 'b', 'b' => 'bbb'], $matcher->match('/en-en'));
        $this->assertEquals(['_route' => 'b', 'b' => 'BBB'], $matcher->match('/en-en/BBB'));
    }

    public function testTrailingRequirementWithDefaultA()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/fr-fr/{a}', ['a' => 'aaa'], ['a' => '.+']));

        $matcher = $this->getUrlMatcher($coll);

        $this->expectException(ResourceNotFoundException::class);
        $matcher->match('/fr-fr/');
    }

    public function testTrailingRequirementWithDefaultB()
    {
        $coll = new RouteCollection();
        $coll->add('b', new Route('/en-en/{b}', ['b' => 'bbb'], ['b' => '.*']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'b', 'b' => ''], $matcher->match('/en-en/'));
    }

    public function testRestrictiveTrailingRequirementWithStaticRouteAfter()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/hello{_}', [], ['_' => '/(?!/)']));
        $coll->add('b', new Route('/hello'));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', '_' => '/'], $matcher->match('/hello/'));
    }

    public function testUtf8VarName()
    {
        $collection = new RouteCollection();
        $collection->add('foo', new Route('/foo/{bär}/{bäz?foo}', [], [], ['utf8' => true]));

        $matcher = $this->getUrlMatcher($collection);

        $this->assertEquals(['_route' => 'foo', 'bär' => 'baz', 'bäz' => 'foo'], $matcher->match('/foo/baz'));
    }

    public function testParameterWithRequirementWithDefault()
    {
        $collection = new RouteCollection();

        $route = new Route('/test/{foo}', ['foo' => 'foo-'], ['foo' => '\w+']);
        $collection->add('test', $route);

        $matcher = $this->getUrlMatcher($collection);

        $result = $matcher->match('/test/foo');
        $this->assertSame('test', $result['_route']);
        $this->assertSame('foo', $result['foo']);

        try {
            $matcher->match('/test/foo-');
        } catch (ResourceNotFoundException $e) {
            $this->assertStringContainsString('No routes found', $e->getMessage());
        }

        $result = $matcher->match('/test');
        $this->assertSame('test', $result['_route']);
        $this->assertSame('foo-', $result['foo']);
    }

    public function testMapping()
    {
        $collection = new RouteCollection();
        $collection->add('a', new Route('/conference/{slug:conference}'));

        $matcher = $this->getUrlMatcher($collection);

        $expected = [
            '_route' => 'a',
            'slug' => 'vienna-2024',
            '_route_mapping' => [
                'slug' => 'conference',
            ],
        ];
        $this->assertEquals($expected, $matcher->match('/conference/vienna-2024'));
    }

    public function testMappingwithAlias()
    {
        $collection = new RouteCollection();
        $collection->add('a', new Route('/conference/{conferenceSlug:conference.slug}'));

        $matcher = $this->getUrlMatcher($collection);

        $expected = [
            '_route' => 'a',
            'conferenceSlug' => 'vienna-2024',
            '_route_mapping' => [
                'conferenceSlug' => [
                    'conference',
                    'slug',
                ],
            ],
        ];
        $this->assertEquals($expected, $matcher->match('/conference/vienna-2024'));
    }

    public function testMoreThanOneTrailingSlashWithTrailingVar()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{slug}/', [], ['slug' => '.+']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', 'slug' => 'members'], $matcher->match('/members/'));
        $this->assertEquals(['_route' => 'a', 'slug' => 'members//'], $matcher->match('/members//'));
        $this->assertEquals(['_route' => 'a', 'slug' => 'members///'], $matcher->match('/members///'));
        $this->assertEquals(['_route' => 'a', 'slug' => 'members/join'], $matcher->match('/members/join/'));
        $this->assertEquals(['_route' => 'a', 'slug' => 'members/join//'], $matcher->match('/members/join//'));
    }

    public function testMoreThanOneTrailingSlashWithSeveralTrailingVars()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{a}/{b}/', [], ['b' => '.+']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', 'a' => 'x', 'b' => 'y'], $matcher->match('/x/y/'));
        $this->assertEquals(['_route' => 'a', 'a' => 'x', 'b' => 'y//'], $matcher->match('/x/y//'));
    }

    public function testMoreThanOneTrailingSlashWithEmptiableTrailingVar()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/{v}/', [], ['v' => '.*']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', 'v' => ''], $matcher->match('/'));
        $this->assertEquals(['_route' => 'a', 'v' => '/'], $matcher->match('//'));
        $this->assertEquals(['_route' => 'a', 'v' => '//'], $matcher->match('///'));
        $this->assertEquals(['_route' => 'a', 'v' => 'a'], $matcher->match('/a/'));
        $this->assertEquals(['_route' => 'a', 'v' => 'a//'], $matcher->match('/a//'));
    }

    public function testTrailingSlashRouteWithEmptiableTrailingVarAfterAStaticPart()
    {
        $coll = new RouteCollection();
        $coll->add('a', new Route('/docs/{path}/', [], ['path' => '.*']));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'a', 'path' => ''], $matcher->match('/docs/'));
        $this->assertEquals(['_route' => 'a', 'path' => '/'], $matcher->match('/docs//'));
        $this->assertEquals(['_route' => 'a', 'path' => '//'], $matcher->match('/docs///'));
    }

    public function testQueryRequirements()
    {
        $coll = new RouteCollection();
        $coll->add('catalog', new Route('/index.php', [], ['_query' => ['page' => 'products|categories']]));
        $coll->add('cart', new Route('/index.php', [], ['_query' => ['page' => 'cart', 'step' => '\\d+']]));
        $coll->add('index', new Route('/index.php'));

        $this->assertEquals(['_route' => 'catalog'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=products'))->match('/index.php'));
        $this->assertEquals(['_route' => 'catalog'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'sort=asc&page=categories'))->match('/index.php'));
        $this->assertEquals(['_route' => 'cart'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'step=2&page=cart'))->match('/index.php'));
        $this->assertEquals(['_route' => 'index'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=cart&step=two'))->match('/index.php'));
        $this->assertEquals(['_route' => 'index'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=productsXL'))->match('/index.php'));
        $this->assertEquals(['_route' => 'index'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'page[]=products'))->match('/index.php'));
        $this->assertEquals(['_route' => 'index'], $this->getUrlMatcher($coll)->match('/index.php'));
    }

    public function testQueryDefaultDoesNotMakeQueryRequirementOptional()
    {
        $coll = new RouteCollection();
        $coll->add('products', new Route('/index.php', ['_query' => ['page' => 'products']], ['_query' => ['page' => 'products']]));
        $coll->add('index', new Route('/index.php', ['_query' => ['page' => 'home']]));

        $this->assertEquals(['_route' => 'products', '_query' => ['page' => 'products']], $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=products'))->match('/index.php'));
        $this->assertEquals(['_route' => 'index', '_query' => ['page' => 'home']], $this->getUrlMatcher($coll)->match('/index.php'));
        $this->assertEquals(['_route' => 'index', '_query' => ['page' => 'home']], $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=cart'))->match('/index.php'));
    }

    public function testQueryRequirementsOnDynamicRoute()
    {
        $coll = new RouteCollection();
        $coll->add('preview', new Route('/blog/{slug}', [], ['_query' => ['preview' => '1']]));
        $coll->add('show', new Route('/blog/{slug}'));

        $this->assertEquals(['_route' => 'preview', 'slug' => 'hello'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'preview=1'))->match('/blog/hello'));
        $this->assertEquals(['_route' => 'show', 'slug' => 'hello'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'preview=0'))->match('/blog/hello'));
    }

    public function testQueryRequirementsAndCondition()
    {
        $coll = new RouteCollection();
        $coll->add('products', new Route('/index.php', [], ['_query' => ['page' => 'products']], condition: 'context.getMethod() == "POST"'));

        $this->assertEquals(['_route' => 'products'], $this->getUrlMatcher($coll, new RequestContext(method: 'POST', queryString: 'page=products'))->match('/index.php'));

        $this->expectException(ResourceNotFoundException::class);

        $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=products'))->match('/index.php');
    }

    public function testMethodIsNotAllowedWhenTheQueryMatches()
    {
        $coll = new RouteCollection();
        $coll->add('products', new Route('/index.php', [], ['_query' => ['page' => 'products']], methods: 'POST'));

        $this->expectExceptionObject(new MethodNotAllowedException(['POST']));

        $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=products'))->match('/index.php');
    }

    public function testRouteIsNotFoundWhenNeitherTheQueryNorTheMethodMatches()
    {
        $coll = new RouteCollection();
        $coll->add('products', new Route('/index.php', [], ['_query' => ['page' => 'products']], methods: 'POST'));

        $this->expectException(ResourceNotFoundException::class);

        $this->getUrlMatcher($coll, new RequestContext(queryString: 'page=cart'))->match('/index.php');
    }

    public function testQueryRequirementsMatchUtf8CharactersWithoutTheUtf8Option()
    {
        $coll = new RouteCollection();
        $coll->add('word', new Route('/search', [], ['_query' => ['q' => '\\w+']]));
        $coll->add('character', new Route('/search', [], ['_query' => ['c' => '.']]));
        $coll->add('search', new Route('/search'));

        $this->assertEquals(['_route' => 'word'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'q=%C3%A9t%C3%A9'))->match('/search'));
        $this->assertEquals(['_route' => 'character'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'c=%C3%A9'))->match('/search'));
    }

    public function testQueryRequirementsDoNotMatchInvalidUtf8()
    {
        $coll = new RouteCollection();
        $coll->add('character', new Route('/search', [], ['_query' => ['c' => '.']]));
        $coll->add('search', new Route('/search'));

        $this->assertEquals(['_route' => 'search'], $this->getUrlMatcher($coll, new RequestContext(queryString: 'c=%FF'))->match('/search'));
    }

    public function testQueryRequirementsReadTheQueryStringOfTheRequest()
    {
        $coll = new RouteCollection();
        $coll->add('products', new Route('/index.php', [], ['_query' => ['page' => 'products']]));
        $coll->add('index', new Route('/index.php'));

        $matcher = $this->getUrlMatcher($coll);

        $this->assertEquals(['_route' => 'products'], $matcher->matchRequest(Request::create('/index.php?page=products')));
        $this->assertEquals(['_route' => 'index'], $matcher->matchRequest(Request::create('/index.php?page=cart')->duplicate(['page' => 'products'])));
    }

    protected function getUrlMatcher(RouteCollection $routes, ?RequestContext $context = null)
    {
        return new UrlMatcher($routes, $context ?? new RequestContext());
    }
}
