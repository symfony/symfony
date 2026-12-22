<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCompiler;

class RouteCompilerTest extends TestCase
{
    #[DataProvider('provideCompileData')]
    public function testCompile($name, $arguments, $prefix, $regex, $variables, $tokens)
    {
        $r = new \ReflectionClass(Route::class);
        $route = $r->newInstanceArgs($arguments);

        $compiled = $route->compile();
        $this->assertEquals($prefix, $compiled->getStaticPrefix(), $name.' (static prefix)');
        $this->assertEquals($regex, $compiled->getRegex(), $name.' (regex)');
        $this->assertEquals($variables, $compiled->getVariables(), $name.' (variables)');
        $this->assertEquals($tokens, $compiled->getTokens(), $name.' (tokens)');
    }

    public static function provideCompileData()
    {
        return [
            [
                'Static route',
                ['/foo'],
                '/foo', '{^/foo$}sD', [], [
                    ['text', '/foo'],
                ],
            ],

            [
                'Route with a variable',
                ['/foo/{bar}'],
                '/foo', '{^/foo/(?P<bar>[^/]++)$}sD', ['bar'], [
                    ['variable', '/', '[^/]++', 'bar'],
                    ['text', '/foo'],
                ],
            ],

            [
                'Route with a variable that has a default value',
                ['/foo/{bar}', ['bar' => 'bar']],
                '/foo', '{^/foo(?:/(?P<bar>[^/]++))?$}sD', ['bar'], [
                    ['variable', '/', '[^/]++', 'bar'],
                    ['text', '/foo'],
                ],
            ],

            [
                'Route with several variables',
                ['/foo/{bar}/{foobar}'],
                '/foo', '{^/foo/(?P<bar>[^/]++)/(?P<foobar>[^/]++)$}sD', ['bar', 'foobar'], [
                    ['variable', '/', '[^/]++', 'foobar'],
                    ['variable', '/', '[^/]++', 'bar'],
                    ['text', '/foo'],
                ],
            ],

            [
                'Route with several variables that have default values',
                ['/foo/{bar}/{foobar}', ['bar' => 'bar', 'foobar' => '']],
                '/foo', '{^/foo(?:/(?P<bar>[^/]++)(?:/(?P<foobar>[^/]++))?)?$}sD', ['bar', 'foobar'], [
                    ['variable', '/', '[^/]++', 'foobar'],
                    ['variable', '/', '[^/]++', 'bar'],
                    ['text', '/foo'],
                ],
            ],

            [
                'Route with several variables but some of them have no default values',
                ['/foo/{bar}/{foobar}', ['bar' => 'bar']],
                '/foo', '{^/foo/(?P<bar>[^/]++)/(?P<foobar>[^/]++)$}sD', ['bar', 'foobar'], [
                    ['variable', '/', '[^/]++', 'foobar'],
                    ['variable', '/', '[^/]++', 'bar'],
                    ['text', '/foo'],
                ],
            ],

            [
                'Route with an optional variable as the first segment',
                ['/{bar}', ['bar' => 'bar']],
                '', '{^/(?P<bar>[^/]++)?$}sD', ['bar'], [
                    ['variable', '/', '[^/]++', 'bar'],
                ],
            ],

            [
                'Route with a requirement of 0',
                ['/{bar}', ['bar' => null], ['bar' => '0']],
                '', '{^/(?P<bar>0)?$}sD', ['bar'], [
                    ['variable', '/', '0', 'bar'],
                ],
            ],

            [
                'Route with an optional variable as the first segment with requirements',
                ['/{bar}', ['bar' => 'bar'], ['bar' => '(foo|bar)']],
                '', '{^/(?P<bar>(?:foo|bar))?$}sD', ['bar'], [
                    ['variable', '/', '(?:foo|bar)', 'bar'],
                ],
            ],

            [
                'Route with only optional variables',
                ['/{foo}/{bar}', ['foo' => 'foo', 'bar' => 'bar']],
                '', '{^/(?:(?P<foo>[^/]++)(?:/(?P<bar>[^/]++))?)?$}sD', ['foo', 'bar'], [
                    ['variable', '/', '[^/]++', 'bar'],
                    ['variable', '/', '[^/]++', 'foo'],
                ],
            ],

            [
                'Route with a variable in last position',
                ['/foo-{bar}'],
                '/foo-', '{^/foo\-(?P<bar>[^/]++)$}sD', ['bar'], [
                    ['variable', '-', '[^/]++', 'bar'],
                    ['text', '/foo'],
                ],
            ],

            [
                'Route with nested placeholders',
                ['/{static{var}static}'],
                '/{static', '{^/\{static(?P<var>[^/]+)static\}$}sD', ['var'], [
                    ['text', 'static}'],
                    ['variable', '', '[^/]+', 'var'],
                    ['text', '/{static'],
                ],
            ],

            [
                'Route without separator between variables',
                ['/{w}{x}{y}{z}.{_format}', ['z' => 'default-z', '_format' => 'html'], ['y' => '(y|Y)']],
                '', '{^/(?P<w>[^/\.]+)(?P<x>[^/\.]+)(?P<y>(?:y|Y))(?:(?P<z>[^/\.]++)(?:\.(?P<_format>[^/]++))?)?$}sD', ['w', 'x', 'y', 'z', '_format'], [
                    ['variable', '.', '[^/]++', '_format'],
                    ['variable', '', '[^/\.]++', 'z'],
                    ['variable', '', '(?:y|Y)', 'y'],
                    ['variable', '', '[^/\.]+', 'x'],
                    ['variable', '/', '[^/\.]+', 'w'],
                ],
            ],

            [
                'Route with a format',
                ['/foo/{bar}.{_format}'],
                '/foo', '{^/foo/(?P<bar>[^/\.]++)\.(?P<_format>[^/]++)$}sD', ['bar', '_format'], [
                    ['variable', '.', '[^/]++', '_format'],
                    ['variable', '/', '[^/\.]++', 'bar'],
                    ['text', '/foo'],
                ],
            ],

            [
                'Static non UTF-8 route',
                ["/fo\xE9"],
                "/fo\xE9", "{^/fo\xE9$}sD", [], [
                    ['text', "/fo\xE9"],
                ],
            ],

            [
                'Route with an explicit UTF-8 requirement',
                ['/{bar}', ['bar' => null], ['bar' => '.'], ['utf8' => true]],
                '', '{^/(?P<bar>.)?$}sDu', ['bar'], [
                    ['variable', '/', '.', 'bar', true],
                ],
            ],
        ];
    }

    #[DataProvider('provideCompileImplicitUtf8Data')]
    public function testCompileImplicitUtf8Data($name, $arguments, $prefix, $regex, $variables, $tokens)
    {
        $r = new \ReflectionClass(Route::class);
        $route = $r->newInstanceArgs($arguments);

        $this->expectException(\LogicException::class);
        $route->compile();
    }

    public static function provideCompileImplicitUtf8Data()
    {
        return [
            [
                'Static UTF-8 route',
                ['/foé'],
                '/foé',
                '{^/foé$}sDu',
                [],
                [
                    ['text', '/foé'],
                ],
            ],

            [
                'Route with an implicit UTF-8 requirement',
                ['/{bar}', ['bar' => null], ['bar' => 'é']],
                '',
                '{^/(?P<bar>é)?$}sDu',
                ['bar'],
                [
                    ['variable', '/', 'é', 'bar', true],
                ],
            ],

            [
                'Route with a UTF-8 class requirement',
                ['/{bar}', ['bar' => null], ['bar' => '\pM']],
                '',
                '{^/(?P<bar>\pM)?$}sDu',
                ['bar'],
                [
                    ['variable', '/', '\pM', 'bar', true],
                ],
            ],

            [
                'Route with a UTF-8 separator',
                ['/foo/{bar}§{_format}', [], [], ['compiler_class' => Utf8RouteCompiler::class]],
                '/foo',
                '{^/foo/(?P<bar>[^/§]++)§(?P<_format>[^/]++)$}sDu',
                ['bar', '_format'],
                [
                    ['variable', '§', '[^/]++', '_format', true],
                    ['variable', '/', '[^/§]++', 'bar', true],
                    ['text', '/foo'],
                ],
            ],
        ];
    }

    #[DataProvider('provideLocalePlaceholders')]
    public function testLocaleOfLocalizedRouteIsInlined(string $path)
    {
        $route = new Route($path, ['_locale' => 'en', '_canonical_route' => 'admin'], ['_locale' => 'en']);
        $compiled = $route->compile();

        $this->assertSame('{^/en/admin$}sD', $compiled->getRegex());
        $this->assertSame([], $compiled->getVariables());
        $this->assertSame('/en/admin', $route->getPath());
    }

    public static function provideLocalePlaceholders(): iterable
    {
        yield ['/{_locale}/admin'];
        yield ['/{!_locale}/admin'];
        yield ['/{!_locale<en|fr>}/admin'];
    }

    public function testRouteWithSameVariableTwice()
    {
        $this->expectException(\LogicException::class);
        $route = new Route('/{name}/{name}');

        $route->compile();
    }

    public function testRouteCharsetMismatch()
    {
        $route = new Route("/\xE9/{bar}", [], ['bar' => '.'], ['utf8' => true]);

        $this->expectException(\LogicException::class);

        $route->compile();
    }

    public function testRequirementCharsetMismatch()
    {
        $route = new Route('/foo/{bar}', [], ['bar' => "\xE9"], ['utf8' => true]);

        $this->expectException(\LogicException::class);

        $route->compile();
    }

    public function testRouteWithFragmentAsPathParameter()
    {
        $route = new Route('/{_fragment}');

        $this->expectException(\InvalidArgumentException::class);

        $route->compile();
    }

    #[DataProvider('provideFirewallAttributes')]
    public function testRouteWithFirewallAsPathParameter(string $attribute)
    {
        $route = new Route('/{'.$attribute.'}');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('cannot contain "%s" as a path parameter', $attribute));

        $route->compile();
    }

    #[DataProvider('provideFirewallAttributes')]
    public function testRouteWithFirewallAsHostParameter(string $attribute)
    {
        $route = new Route('/admin', [], [], [], '{'.$attribute.'}.example.com');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('cannot contain "%s" as a host parameter', $attribute));

        $route->compile();
    }

    public static function provideFirewallAttributes(): iterable
    {
        yield ['_firewall'];
        yield ['_firewall_context'];
    }

    #[DataProvider('provideFirewallMappings')]
    public function testRouteMappingParameterToFirewall(string $path, string $host, array $defaults, array $options, string $message)
    {
        $route = new Route($path, $defaults, [], $options, $host);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $route->compile();
    }

    public static function provideFirewallMappings(): iterable
    {
        yield 'inline' => ['/switch/{name:_firewall}', '', [], [], 'cannot map the "name" path parameter to "_firewall"'];
        yield 'inline with property' => ['/switch/{name:_firewall.id}', '', [], [], 'cannot map the "name" path parameter to "_firewall"'];
        yield 'inline context' => ['/switch/{name:_firewall_context}', '', [], [], 'cannot map the "name" path parameter to "_firewall_context"'];
        yield 'inline in host' => ['/admin', '{name:_firewall}.example.com', [], [], 'cannot map the "name" host parameter to "_firewall"'];
        yield 'default' => ['/switch/{name}', '', ['_route_mapping' => ['name' => '_firewall_context']], [], 'cannot map the "name" path parameter to "_firewall_context"'];
        yield 'option' => ['/switch/{name}', '', [], ['mapping' => ['name' => '_firewall']], 'cannot map the "name" path parameter to "_firewall"'];
        yield 'option with property' => ['/switch/{name}', '{sub}.example.com', [], ['mapping' => ['sub' => ['_firewall_context', 'id']]], 'cannot map the "sub" host parameter to "_firewall_context"'];
    }

    public function testRouteMappingParameterNextToFirewallDefault()
    {
        $route = new Route('/switch/{name:user}', ['_firewall' => 'main'], [], ['mapping' => ['name' => 'user']]);

        $this->assertSame(['name'], $route->compile()->getVariables());
    }

    #[DataProvider('provideControllerAndFirewallAsParameter')]
    public function testRouteWithControllerOrFirewallAsParameter(string $path, string $host, string $message)
    {
        $route = new Route($path, ['_controller' => 'App\Controller\PageController::show'], [], [], $host);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $route->compile();
    }

    public static function provideControllerAndFirewallAsParameter(): iterable
    {
        yield ['/page/{_controller}', '', 'Route pattern "/page/{_controller}" cannot contain "_controller" as a path parameter.'];
        yield ['/page.{a<.*>}{_controller<passthru>}', '', 'cannot contain "_controller" as a path parameter'];
        yield ['/page/{_firewall_context}', '', 'Route pattern "/page/{_firewall_context}" cannot contain "_firewall_context" as a path parameter.'];
        yield ['/page', '{_controller}.example.com', 'Route host "{_controller}.example.com" cannot contain "_controller" as a host parameter.'];
        yield ['/page', '{_firewall_context}.example.com', 'Route host "{_firewall_context}.example.com" cannot contain "_firewall_context" as a host parameter.'];
        yield ['/page/{name:_controller}', '', 'Route pattern "/page/{name}" cannot map the "name" path parameter to "_controller".'];
        yield ['/page/{name:_controller.0}', '', 'Route pattern "/page/{name}" cannot map the "name" path parameter to "_controller".'];
        yield ['/page', '{name:_firewall_context}.example.com', 'Route host "{name}.example.com" cannot map the "name" host parameter to "_firewall_context".'];
    }

    #[DataProvider('getRedirectionsWithTargetAsParameter')]
    public function testRouteWithTargetOfItsRedirectionAsParameter(string $path, string $host, array $defaults, string $message)
    {
        $route = new Route($path, $defaults, ['path' => '.+'], [], $host);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $route->compile();
    }

    public static function getRedirectionsWithTargetAsParameter()
    {
        foreach (['Symfony\Bundle\FrameworkBundle\Controller\RedirectController', 'Symfony\Component\Routing\Controller\RedirectController'] as $class) {
            $toUrl = ['_controller' => $class.'::urlRedirectAction', 'path' => '/home'];
            $toRoute = ['_controller' => $class.'::redirectAction', 'route' => 'home'];

            yield ['/go/{path}', '', $toUrl, 'Route pattern "/go/{path}" cannot contain "path" as a path parameter: it would override the target of the redirection.'];
            yield ['/go/{path<.+>}', '', $toUrl, 'cannot contain "path" as a path parameter'];
            yield ['/go/{!path}', '', $toUrl, 'cannot contain "path" as a path parameter'];
            yield ['/go', '{path}.example.com', $toUrl, 'Route host "{path}.example.com" cannot contain "path" as a host parameter: it would override the target of the redirection.'];
            yield ['/doc/{route}', '', $toRoute, 'cannot contain "route" as a path parameter'];
            yield ['/doc', '{route}.example.com', $toRoute, 'cannot contain "route" as a host parameter'];
            yield ['/go/{path}', '', ['_controller' => $class, 'path' => '/home'], 'cannot contain "path" as a path parameter'];
            yield ['/doc/{route}', '', ['_controller' => $class, 'route' => 'home'], 'cannot contain "route" as a path parameter'];
            yield ['/go/{path}', '', ['_controller' => $class.'::__invoke', 'path' => '/home'], 'cannot contain "path" as a path parameter'];
            yield ['/go/{path}', '', ['_controller' => '\\'.$class.'::urlRedirectAction', 'path' => '/home'], 'cannot contain "path" as a path parameter'];
            yield ['/go/{path}', '', ['_controller' => [$class, 'urlRedirectAction'], 'path' => '/home'], 'cannot contain "path" as a path parameter'];
        }
    }

    public function testRouteWithParameterNextToTargetOfItsRedirection()
    {
        $urlRedirect = 'Symfony\Bundle\FrameworkBundle\Controller\RedirectController::urlRedirectAction';

        // a parameter that is not the one holding the target
        $route = new Route('/doc/{version}', ['_controller' => $urlRedirect, 'path' => '/doc/current']);
        $this->assertSame(['version'], $route->compile()->getVariables());

        // the default holding the target is absent or null, so the route is written for the URL to give it
        $route = new Route('/go/{path}', ['_controller' => $urlRedirect]);
        $this->assertSame(['path'], $route->compile()->getVariables());
        $route = new Route('/go/{path?}', ['_controller' => $urlRedirect]);
        $this->assertSame(['path'], $route->compile()->getVariables());

        // another controller reads its "path" argument the way it wants
        $route = new Route('/go/{path}', ['_controller' => 'App\Controller\GoController::go', 'path' => '/home']);
        $this->assertSame(['path'], $route->compile()->getVariables());

        // the target of a redirection to a route is held by "route", not by "path"
        $route = new Route('/doc/{path}', ['_controller' => 'Symfony\Bundle\FrameworkBundle\Controller\RedirectController::redirectAction', 'route' => 'doc_page'], ['path' => '.+']);
        $this->assertSame(['path'], $route->compile()->getVariables());
    }

    #[DataProvider('getVariableNamesStartingWithADigit')]
    public function testRouteWithVariableNameStartingWithADigit(string $name)
    {
        $this->expectException(\DomainException::class);
        $route = new Route('/{'.$name.'}');
        $route->compile();
    }

    public static function getVariableNamesStartingWithADigit()
    {
        return [
            ['09'],
            ['123'],
            ['1e2'],
        ];
    }

    #[DataProvider('provideCompileWithHostData')]
    public function testCompileWithHost(string $name, array $arguments, string $prefix, string $regex, array $variables, array $pathVariables, array $tokens, string $hostRegex, array $hostVariables, array $hostTokens)
    {
        $r = new \ReflectionClass(Route::class);
        $route = $r->newInstanceArgs($arguments);

        $compiled = $route->compile();
        $this->assertEquals($prefix, $compiled->getStaticPrefix(), $name.' (static prefix)');
        $this->assertEquals($regex, str_replace(["\n", ' '], '', $compiled->getRegex()), $name.' (regex)');
        $this->assertEquals($variables, $compiled->getVariables(), $name.' (variables)');
        $this->assertEquals($pathVariables, $compiled->getPathVariables(), $name.' (path variables)');
        $this->assertEquals($tokens, $compiled->getTokens(), $name.' (tokens)');
        $this->assertEquals($hostRegex, str_replace(["\n", ' '], '', $compiled->getHostRegex()), $name.' (host regex)');
        $this->assertEquals($hostVariables, $compiled->getHostVariables(), $name.' (host variables)');
        $this->assertEquals($hostTokens, $compiled->getHostTokens(), $name.' (host tokens)');
    }

    public static function provideCompileWithHostData()
    {
        return [
            [
                'Route with host pattern',
                ['/hello', [], [], [], 'www.example.com'],
                '/hello', '{^/hello$}sD', [], [], [
                    ['text', '/hello'],
                ],
                '{^www\.example\.com$}sDi', [], [
                    ['text', 'www.example.com'],
                ],
            ],
            [
                'Route with host pattern and some variables',
                ['/hello/{name}', [], [], [], 'www.example.{tld}'],
                '/hello', '{^/hello/(?P<name>[^/]++)$}sD', ['tld', 'name'], ['name'], [
                    ['variable', '/', '[^/]++', 'name'],
                    ['text', '/hello'],
                ],
                '{^www\.example\.(?P<tld>[^\.]++)$}sDi', ['tld'], [
                    ['variable', '.', '[^\.]++', 'tld'],
                    ['text', 'www.example'],
                ],
            ],
            [
                'Route with variable at beginning of host',
                ['/hello', [], [], [], '{locale}.example.{tld}'],
                '/hello', '{^/hello$}sD', ['locale', 'tld'], [], [
                    ['text', '/hello'],
                ],
                '{^(?P<locale>[^\.]++)\.example\.(?P<tld>[^\.]++)$}sDi', ['locale', 'tld'], [
                    ['variable', '.', '[^\.]++', 'tld'],
                    ['text', '.example'],
                    ['variable', '', '[^\.]++', 'locale'],
                ],
            ],
            [
                'Route with host variables that has a default value',
                ['/hello', ['locale' => 'a', 'tld' => 'b'], [], [], '{locale}.example.{tld}'],
                '/hello', '{^/hello$}sD', ['locale', 'tld'], [], [
                    ['text', '/hello'],
                ],
                '{^(?P<locale>[^\.]++)\.example\.(?P<tld>[^\.]++)$}sDi', ['locale', 'tld'], [
                    ['variable', '.', '[^\.]++', 'tld'],
                    ['text', '.example'],
                    ['variable', '', '[^\.]++', 'locale'],
                ],
            ],
        ];
    }

    public function testRouteWithTooLongVariableName()
    {
        $route = new Route(\sprintf('/{%s}', str_repeat('a', RouteCompiler::VARIABLE_MAXIMUM_LENGTH + 1)));

        $this->expectException(\DomainException::class);

        $route->compile();
    }

    #[DataProvider('provideRemoveCapturingGroup')]
    public function testRemoveCapturingGroup(string $regex, string $requirement)
    {
        $route = new Route('/{foo}', [], ['foo' => $requirement]);

        $this->assertSame($regex, $route->compile()->getRegex());
    }

    public static function provideRemoveCapturingGroup()
    {
        yield ['{^/(?P<foo>a(?:b|c)(?:d|e)f)$}sD', 'a(b|c)(d|e)f'];
        yield ['{^/(?P<foo>a\(b\)c)$}sD', 'a\(b\)c'];
        yield ['{^/(?P<foo>(?:b))$}sD', '(?:b)'];
        yield ['{^/(?P<foo>(?(b)b))$}sD', '(?(b)b)'];
        yield ['{^/(?P<foo>(*F))$}sD', '(*F)'];
        yield ['{^/(?P<foo>(?:(?:foo)))$}sD', '((foo))'];
        yield ['{^/(?P<foo>a(?:b)(?:c)(?:d))$}sD', "a(?P<x>b)(?<y>c)(?'z'd)"];
        yield ['{^/(?P<foo>(?:(?:b)))$}sD', '(?<x>(b))'];
        yield ['{^/(?P<foo>(?<=a)b(?<!c))$}sD', '(?<=a)b(?<!c)'];
    }

    #[DataProvider('provideInvalidQueryRequirements')]
    public function testQueryRequirementMustBeAValidRegularExpression(string $regex)
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The requirement "%s" of the query parameter "page" of route "/index.php" is not a valid regular expression.', $regex));

        RouteCompiler::compile(new Route('/index.php', [], ['_query' => ['page' => $regex]]));
    }

    public static function provideInvalidQueryRequirements(): iterable
    {
        yield 'unbalanced parenthesis' => ['('];
        yield 'closing delimiter' => ['a}'];
        yield 'invalid UTF-8' => ["\xFF"];
    }
}

class Utf8RouteCompiler extends RouteCompiler
{
    public const SEPARATORS = '/§';
}
