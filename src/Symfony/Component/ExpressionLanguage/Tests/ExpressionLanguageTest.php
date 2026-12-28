<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ExpressionLanguage\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\ExpressionLanguage\ConstantFunctionProvider;
use Symfony\Component\ExpressionLanguage\Exception\DivisionByZeroError;
use Symfony\Component\ExpressionLanguage\Exception\ExceptionInterface;
use Symfony\Component\ExpressionLanguage\Exception\LogicException;
use Symfony\Component\ExpressionLanguage\Exception\RuntimeException;
use Symfony\Component\ExpressionLanguage\Exception\TypeError;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\ParsedExpression;
use Symfony\Component\ExpressionLanguage\Parser;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Symfony\Component\ExpressionLanguage\Tests\Fixtures\FooBackedEnum;
use Symfony\Component\ExpressionLanguage\Tests\Fixtures\FooEnum;
use Symfony\Component\ExpressionLanguage\Tests\Fixtures\TestProvider;

class ExpressionLanguageTest extends TestCase
{
    public function testCachedParse()
    {
        $cacheMock = $this->createMock(CacheItemPoolInterface::class);
        $cacheItemMock = $this->createMock(CacheItemInterface::class);
        $savedParsedExpression = null;
        $expressionLanguage = new ExpressionLanguage($cacheMock);

        $cacheMock
            ->expects($this->once())
            ->method('getItem')
            ->with('1%20%2B%201%2F%2F')
            ->willReturn($cacheItemMock)
        ;

        $cacheItemMock
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function () use (&$savedParsedExpression) {
                return $savedParsedExpression;
            })
        ;

        $cacheItemMock
            ->expects($this->exactly(1))
            ->method('set')
            ->with($this->isInstanceOf(ParsedExpression::class))
            ->willReturnCallback(static function ($parsedExpression) use (&$savedParsedExpression, $cacheItemMock) {
                $savedParsedExpression = $parsedExpression;

                return $cacheItemMock;
            })
        ;

        $cacheMock
            ->expects($this->exactly(1))
            ->method('save')
            ->with($cacheItemMock)
            ->willReturn(true)
        ;

        $parsedExpression = $expressionLanguage->parse('1 + 1', []);
        $this->assertSame($savedParsedExpression, $parsedExpression);

        $parsedExpression = $expressionLanguage->parse('1 + 1', []);
        $this->assertSame($savedParsedExpression, $parsedExpression);
    }

    public function testKeepsTheLastUsedParsedExpressionsInMemory()
    {
        $cache = new TraceableAdapter(new ArrayAdapter());
        $expressionLanguage = new ExpressionLanguage($cache);

        for ($i = 0; $i < 1024; ++$i) {
            $expressionLanguage->parse((string) $i, []);
        }

        $expressionLanguage->parse('0', []);
        $expressionLanguage->parse('1024', []);
        $cache->clearCalls();

        $expressionLanguage->parse('0', []);
        $expressionLanguage->parse('1024', []);
        $this->assertSame([], $cache->getCalls());

        $expressionLanguage->parse('1', []);
        $this->assertSame(['getItem'], array_column($cache->getCalls(), 'name'));
    }

    #[DataProvider('basicPhpFunctionProvider')]
    public function testBasicPhpFunction($expression, $expected, $compiled)
    {
        $expressionLanguage = new ExpressionLanguage();
        $this->assertSame($expected, $expressionLanguage->evaluate($expression));
        $this->assertSame($compiled, $expressionLanguage->compile($expression));
    }

    public static function basicPhpFunctionProvider()
    {
        return [
            ['min(1,2,3)', 1, '\min(1, 2, 3)'],
            ['max(1,2,3)', 3, '\max(1, 2, 3)'],
        ];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testConstantFunction()
    {
        $this->expectUserDeprecationMessage('Since symfony/expression-language 8.2: Using the built-in "constant()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.');
        $expressionLanguage = new ExpressionLanguage();
        $this->assertSame(\PHP_VERSION, $expressionLanguage->evaluate('constant("PHP_VERSION")'));
        $this->assertSame('\constant("PHP_VERSION")', $expressionLanguage->compile('constant("PHP_VERSION")'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEnumFunctionWithConstantThrows()
    {
        $this->expectUserDeprecationMessage('Since symfony/expression-language 8.2: Using the built-in "enum()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.');
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The string "PHP_VERSION" is not the name of a valid enum case.');
        $expressionLanguage = new ExpressionLanguage();
        $expressionLanguage->evaluate('enum("PHP_VERSION")');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testCompiledEnumFunctionWithConstantThrows()
    {
        $this->expectUserDeprecationMessage('Since symfony/expression-language 8.2: Using the built-in "enum()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.');
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('The string "PHP_VERSION" is not the name of a valid enum case.');
        $expressionLanguage = new ExpressionLanguage();
        eval($expressionLanguage->compile('enum("PHP_VERSION")').';');
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testEnumFunction()
    {
        $this->expectUserDeprecationMessage('Since symfony/expression-language 8.2: Using the built-in "enum()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.');
        $expressionLanguage = new ExpressionLanguage();
        $this->assertSame(FooEnum::Foo, $expressionLanguage->evaluate('enum("Symfony\\\\Component\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooEnum::Foo")'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testCompiledEnumFunction()
    {
        $this->expectUserDeprecationMessage('Since symfony/expression-language 8.2: Using the built-in "enum()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.');
        $result = null;
        $expressionLanguage = new ExpressionLanguage();
        eval(\sprintf('$result = %s;', $expressionLanguage->compile('enum("Symfony\\\\Component\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooEnum::Foo")')));

        $this->assertSame(FooEnum::Foo, $result);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testBackedEnumFunction()
    {
        $this->expectUserDeprecationMessage('Since symfony/expression-language 8.2: Using the built-in "enum()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.');
        $expressionLanguage = new ExpressionLanguage();
        $this->assertSame(FooBackedEnum::Bar, $expressionLanguage->evaluate('enum("Symfony\\\\Component\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooBackedEnum::Bar")'));
        $this->assertSame('Foo', $expressionLanguage->evaluate('enum("Symfony\\\\Component\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooBackedEnum::Bar").value'));
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testCompiledEnumFunctionWithBackedEnum()
    {
        $this->expectUserDeprecationMessage('Since symfony/expression-language 8.2: Using the built-in "enum()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.');
        $result = null;
        $expressionLanguage = new ExpressionLanguage();
        eval(\sprintf('$result = %s;', $expressionLanguage->compile('enum("Symfony\\\\Component\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooBackedEnum::Bar")')));

        $this->assertSame(FooBackedEnum::Bar, $result);
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    #[DataProvider('provideBuiltinConstantFunctions')]
    public function testLintingBuiltinConstantFunctionsIsDeprecated(string $function)
    {
        $this->expectUserDeprecationMessage(\sprintf('Since symfony/expression-language 8.2: Using the built-in "%s()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.', $function));

        (new ExpressionLanguage())->lint($function.'("PHP_VERSION")', []);
    }

    public static function provideBuiltinConstantFunctions(): iterable
    {
        yield ['constant'];
        yield ['enum'];
    }

    #[Group('legacy')]
    #[IgnoreDeprecations]
    public function testCompiledEnumFunctionInsideExpression()
    {
        $this->expectUserDeprecationMessage('Since symfony/expression-language 8.2: Using the built-in "enum()" expression function is deprecated, register a "Symfony\Component\ExpressionLanguage\ConstantFunctionProvider" listing the allowed constants instead.');

        $expressionLanguage = new ExpressionLanguage();
        $enum = 'enum("Symfony\\\\Component\\\\ExpressionLanguage\\\\Tests\\\\Fixtures\\\\FooEnum::Foo")';
        $foo = null;
        $v = 'bar';

        $this->assertFalse(eval(\sprintf('return %s;', $expressionLanguage->compile($enum.' == foo', ['foo']))));
        $this->assertFalse(eval(\sprintf('return %s;', $expressionLanguage->compile('foo == '.$enum, ['foo']))));
        $this->assertSame('Foobar', eval(\sprintf('return %s;', $expressionLanguage->compile($enum.'.name ~ v', ['v']))));
        $this->assertSame([FooEnum::Foo, 'bar'], eval(\sprintf('return %s;', $expressionLanguage->compile('['.$enum.', v]', ['v']))));
        $this->assertSame('bar', $v);
    }

    #[DataProvider('providerTestCases')]
    public function testProviders(iterable $providers)
    {
        $expressionLanguage = new ExpressionLanguage(null, $providers);
        $this->assertSame('foo', $expressionLanguage->evaluate('identity("foo")'));
        $this->assertSame('"foo"', $expressionLanguage->compile('identity("foo")'));
        $this->assertSame('FOO', $expressionLanguage->evaluate('strtoupper("foo")'));
        $this->assertSame('\strtoupper("foo")', $expressionLanguage->compile('strtoupper("foo")'));
        $this->assertSame('foo', $expressionLanguage->evaluate('strtolower("FOO")'));
        $this->assertSame('\strtolower("FOO")', $expressionLanguage->compile('strtolower("FOO")'));
        $this->assertTrue($expressionLanguage->evaluate('fn_namespaced()'));
        $this->assertSame('\Symfony\Component\ExpressionLanguage\Tests\Fixtures\fn_namespaced()', $expressionLanguage->compile('fn_namespaced()'));
    }

    public static function providerTestCases(): iterable
    {
        yield 'array' => [[new TestProvider()]];
        yield 'Traversable' => [(static function () {
            yield new TestProvider();
        })()];
    }

    #[DataProvider('shortCircuitProviderEvaluate')]
    public function testShortCircuitOperatorsEvaluate($expression, array $values, $expected)
    {
        $expressionLanguage = new ExpressionLanguage();
        $this->assertSame($expected, $expressionLanguage->evaluate($expression, $values));
    }

    #[DataProvider('shortCircuitProviderCompile')]
    public function testShortCircuitOperatorsCompile($expression, array $names, $expected)
    {
        $result = null;
        $expressionLanguage = new ExpressionLanguage();
        eval(\sprintf('$result = %s;', $expressionLanguage->compile($expression, $names)));
        $this->assertSame($expected, $result);
    }

    public function testShortTernaryUsesItsConditionOnce()
    {
        $counter = new class {
            public $calls = 0;

            public function next()
            {
                return ++$this->calls;
            }
        };
        $expression = '((counter.next() ?: 0) ?: 0) ?: 0';
        $expressionLanguage = new ExpressionLanguage();

        $this->assertSame(1, $expressionLanguage->evaluate($expression, ['counter' => $counter]));

        $result = null;
        $counter->calls = 0;
        eval(\sprintf('$result = %s;', $expressionLanguage->compile($expression, ['counter'])));
        $this->assertSame(1, $result);
    }

    public function testParseThrowsInsteadOfNotice()
    {
        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Unexpected end of expression around position 6 for expression `node.`.');
        $expressionLanguage = new ExpressionLanguage();
        $expressionLanguage->parse('node.', ['node']);
    }

    public function testParseReturnsObjectOnAlreadyParsedExpression()
    {
        $expressionLanguage = new ExpressionLanguage();
        $expression = $expressionLanguage->parse('1 + 1', []);

        $this->assertSame($expression, $expressionLanguage->parse($expression, []));
    }

    public static function shortCircuitProviderEvaluate()
    {
        $object = new class(static::fail(...)) {
            private \Closure $fail;

            public function __construct(\Closure $fail)
            {
                $this->fail = $fail;
            }

            public function foo()
            {
                ($this->fail)();
            }
        };

        return [
            ['false and object.foo()', ['object' => $object], false],
            ['false && object.foo()', ['object' => $object], false],
            ['true || object.foo()', ['object' => $object], true],
            ['true or object.foo()', ['object' => $object], true],
        ];
    }

    public static function shortCircuitProviderCompile()
    {
        return [
            ['false and foo', ['foo' => 'foo'], false],
            ['false && foo', ['foo' => 'foo'], false],
            ['true || foo', ['foo' => 'foo'], true],
            ['true or foo', ['foo' => 'foo'], true],
        ];
    }

    public function testCachingForOverriddenVariableNames()
    {
        $expressionLanguage = new ExpressionLanguage();
        $expression = 'a + b';
        $expressionLanguage->evaluate($expression, ['a' => 1, 'b' => 1]);
        $result = $expressionLanguage->compile($expression, ['a', 'B' => 'b']);
        $this->assertSame('($a + $B)', $result);
    }

    public function testStrictEquality()
    {
        $expressionLanguage = new ExpressionLanguage();
        $expression = '123 === a';
        $result = $expressionLanguage->compile($expression, ['a']);
        $this->assertSame('(123 === $a)', $result);
    }

    public function testCachingWithDifferentNamesOrder()
    {
        $cacheMock = $this->createMock(CacheItemPoolInterface::class);
        $cacheItemMock = $this->createMock(CacheItemInterface::class);
        $expressionLanguage = new ExpressionLanguage($cacheMock);
        $savedParsedExpression = null;

        $cacheMock
            ->expects($this->once())
            ->method('getItem')
            ->with('a%20%2B%20b%2F%2Fa%7CB%3Ab')
            ->willReturn($cacheItemMock)
        ;

        $cacheItemMock
            ->expects($this->once())
            ->method('get')
            ->willReturnCallback(static function () use (&$savedParsedExpression) {
                return $savedParsedExpression;
            })
        ;

        $cacheItemMock
            ->expects($this->exactly(1))
            ->method('set')
            ->with($this->isInstanceOf(ParsedExpression::class))
            ->willReturnCallback(static function ($parsedExpression) use (&$savedParsedExpression, $cacheItemMock) {
                $savedParsedExpression = $parsedExpression;

                return $cacheItemMock;
            })
        ;

        $cacheMock
            ->expects($this->exactly(1))
            ->method('save')
            ->with($cacheItemMock)
            ->willReturn(true)
        ;

        $expression = 'a + b';
        $expressionLanguage->compile($expression, ['a', 'B' => 'b']);
        $expressionLanguage->compile($expression, ['B' => 'b', 'a']);
    }

    public function testOperatorCollisions()
    {
        $expressionLanguage = new ExpressionLanguage();
        $expression = 'foo.not in [bar]';
        $compiled = $expressionLanguage->compile($expression, ['foo', 'bar']);
        $this->assertSame('\in_array($foo->not, [0 => $bar], true)', $compiled);

        $result = $expressionLanguage->evaluate($expression, ['foo' => (object) ['not' => 'test'], 'bar' => 'test']);
        $this->assertTrue($result);
    }

    #[DataProvider('provideNotOperatorAfterPunctuation')]
    public function testNotOperatorAfterPunctuation(string $expression, mixed $expected)
    {
        $expressionLanguage = new ExpressionLanguage();
        $expressionLanguage->register('both', static fn ($a, $b) => \sprintf('(%s && %s)', $a, $b), static fn ($values, $a, $b) => $a && $b);

        $this->assertSame($expected, $expressionLanguage->evaluate($expression, ['foo' => false]));

        $foo = false;
        $this->assertSame($expected, eval(\sprintf('return %s;', $expressionLanguage->compile($expression, ['foo']))));
    }

    public static function provideNotOperatorAfterPunctuation(): iterable
    {
        yield 'array' => ['[not foo, 1]', [true, 1]];
        yield 'array without whitespace' => ['[1,not foo]', [1, true]];
        yield 'array access' => ['["a", "b"][not foo]', 'b'];
        yield 'function arguments' => ['both(true,not foo)', true];
        yield 'hash value' => ['{a:not foo}', ['a' => true]];
        yield 'ternary' => ['foo ?not foo:not (not foo)', false];
        yield 'unary operator' => ['!not foo', false];
        yield 'binary operator' => ['true==not foo', true];
        yield 'hash key' => ['{not : 1}', ['not' => 1]];
    }

    #[DataProvider('getRegisterCallbacks')]
    public function testRegisterAfterParse($registerCallback)
    {
        $this->expectException(LogicException::class);
        $el = new ExpressionLanguage();
        $el->parse('1 + 1', []);
        $registerCallback($el);
    }

    #[DataProvider('getRegisterCallbacks')]
    public function testRegisterAfterEval($registerCallback)
    {
        $this->expectException(LogicException::class);
        $el = new ExpressionLanguage();
        $el->evaluate('1 + 1');
        $registerCallback($el);
    }

    #[DataProvider('provideNullSafe')]
    public function testNullSafeEvaluate($expression, $foo)
    {
        $expressionLanguage = new ExpressionLanguage();
        $this->assertNull($expressionLanguage->evaluate($expression, ['foo' => $foo]));
    }

    #[DataProvider('provideNullSafe')]
    public function testNullSafeCompile($expression, $foo)
    {
        $expressionLanguage = new ExpressionLanguage();
        $this->assertNull(eval(\sprintf('return %s;', $expressionLanguage->compile($expression, ['foo' => 'foo']))));
    }

    public static function provideNullSafe()
    {
        $foo = new class extends \stdClass {
            public function bar()
            {
                return null;
            }
        };

        yield ['foo?.bar', null];
        yield ['foo?.bar()', null];
        yield ['foo.bar?.baz', (object) ['bar' => null]];
        yield ['foo.bar?.baz()', (object) ['bar' => null]];
        yield ['foo["bar"]?.baz', ['bar' => null]];
        yield ['foo["bar"]?.baz()', ['bar' => null]];
        yield ['foo.bar()?.baz', $foo];
        yield ['foo.bar()?.baz()', $foo];
        yield ['foo?.[0]', null];
        yield ['foo?.[0].bar', null];

        yield ['foo?.bar.baz', null];
        yield ['foo?.bar["baz"]', null];
        yield ['foo?.bar["baz"]["qux"]', null];
        yield ['foo?.bar["baz"]["qux"].quux', null];
        yield ['foo?.bar["baz"]["qux"].quux()', null];
        yield ['foo?.bar().baz', null];
        yield ['foo?.bar()["baz"]', null];
        yield ['foo?.bar()["baz"]["qux"]', null];
        yield ['foo?.bar()["baz"]["qux"].quux', null];
        yield ['foo?.bar()["baz"]["qux"].quux()', null];
    }

    #[DataProvider('provideInvalidNullSafe')]
    public function testNullSafeEvaluateFails($expression, $foo, $message)
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        $expressionLanguage->evaluate($expression, ['foo' => $foo]);
    }

    #[DataProvider('provideInvalidNullSafe')]
    public function testNullSafeCompileFails($expression, $foo, $message)
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->expectException(\ErrorException::class);

        set_error_handler(static function (int $errno, string $errstr, ?string $errfile = null, ?int $errline = null): bool {
            if ($errno & (\E_WARNING | \E_USER_WARNING) && (str_contains($errstr, 'Attempt to read property') || str_contains($errstr, 'Trying to access'))) {
                throw new \ErrorException($errstr, 0, $errno, $errfile, $errline);
            }

            return false;
        });

        try {
            eval(\sprintf('return %s;', $expressionLanguage->compile($expression, ['foo' => 'foo'])));
        } finally {
            restore_error_handler();
        }
    }

    public function testNullSafeEvaluateFailsWithReusedParsedExpression()
    {
        $expressionLanguage = new ExpressionLanguage();

        foreach (self::provideInvalidNullSafe() as [$expression, $foo, $message]) {
            $parsedExpression = $expressionLanguage->parse($expression, ['foo']);
            $this->assertNull($expressionLanguage->evaluate($parsedExpression, ['foo' => null]));

            try {
                $expressionLanguage->evaluate($parsedExpression, ['foo' => $foo]);
            } catch (\RuntimeException $e) {
                $this->assertSame($message, $e->getMessage());
                continue;
            }

            $this->fail(\sprintf('Evaluating "%s" again should throw.', $expression));
        }
    }

    public function testNullSafeEvaluateFailsWhileAnotherFiberEvaluatesTheSameParsedExpression()
    {
        $expressionLanguage = new ExpressionLanguage();
        $parsedExpression = $expressionLanguage->parse('foo?.bar().baz', ['foo']);
        $foo = new class {
            public function bar()
            {
                \Fiber::suspend();

                return null;
            }
        };

        $fiber = new \Fiber(static fn () => $expressionLanguage->evaluate($parsedExpression, ['foo' => $foo]));
        $fiber->start();

        $this->assertNull($expressionLanguage->evaluate($parsedExpression, ['foo' => null]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get property "baz" of non-object "foo?.bar()".');

        $fiber->resume();
    }

    public static function provideInvalidNullSafe()
    {
        yield ['foo?.bar.baz', (object) ['bar' => null], 'Unable to get property "baz" of non-object "foo?.bar".'];
        yield ['foo?.bar["baz"]', (object) ['bar' => null], 'Unable to get an item of non-array "foo?.bar".'];
        yield ['foo?.bar["baz"].qux.quux', (object) ['bar' => ['baz' => null]], 'Unable to get property "qux" of non-object "foo?.bar["baz"]".'];
        yield ['foo?.[0].bar', [null], 'Unable to get property "bar" of non-object "foo?.[0]".'];
    }

    #[DataProvider('provideNullCoalescing')]
    public function testNullCoalescingEvaluate($expression, $foo)
    {
        $expressionLanguage = new ExpressionLanguage();
        $this->assertSame($expressionLanguage->evaluate($expression, ['foo' => $foo]), 'default');
    }

    #[DataProvider('provideNullCoalescing')]
    public function testNullCoalescingCompile($expression, $foo)
    {
        $expressionLanguage = new ExpressionLanguage();
        $this->assertSame(eval(\sprintf('return %s;', $expressionLanguage->compile($expression, ['foo' => 'foo']))), 'default');
    }

    public function testNullCoalescingOfAnUnknownNameInsideAnOperation()
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->assertSame(1, $expressionLanguage->evaluate('1 + bar ?? 2'));
        $this->assertSame(1, eval(\sprintf('return %s;', $expressionLanguage->compile('1 + bar ?? 2'))));
    }

    public function testNullCoalescingEvaluateFailsOnObjectWithoutArrayAccess()
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get an item of non-array "foo".');

        $expressionLanguage->evaluate('foo["bar"] ?? "default"', ['foo' => new \stdClass()]);
    }

    public function testNullSafeArrayCoalescingFailsOnObjectWithoutArrayAccess()
    {
        $expressionLanguage = new ExpressionLanguage();
        $foo = new \stdClass();

        try {
            $expressionLanguage->evaluate('foo?.["bar"] ?? "default"', ['foo' => $foo]);
            $this->fail('Expected RuntimeException to be thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to get an item of non-array "foo".', $e->getMessage());
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get an item of non-array "foo".');

        eval(\sprintf('return %s;', $expressionLanguage->compile('foo?.["bar"] ?? "default"', ['foo'])));
    }

    public function testNullSafeArrayCoalescingDoesNotShortCircuitMethodCallOnNullItem()
    {
        $expressionLanguage = new ExpressionLanguage();
        $foo = ['bar' => null];

        try {
            $expressionLanguage->evaluate('foo?.["bar"].baz() ?? "default"', ['foo' => $foo]);
            $this->fail('Expected RuntimeException to be thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to call method "baz" of non-object "foo?.["bar"]".', $e->getMessage());
        }

        $this->expectException(\Error::class);
        eval(\sprintf('return %s;', $expressionLanguage->compile('foo?.["bar"].baz() ?? "default"', ['foo'])));
    }

    public function testNullCoalescingEvaluateDoesNotCoalesceNullSafeArrayKey()
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get an item of non-array "bar".');

        $expressionLanguage->evaluate('foo?.[bar?.["baz"]] ?? "default"', ['foo' => [], 'bar' => 'bar']);
    }

    public function testNullCoalescingCompileDoesNotCoalesceNullSafeArrayKey()
    {
        $expressionLanguage = new ExpressionLanguage();
        $foo = [];
        $bar = 'bar';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get an item of non-array "bar".');

        eval(\sprintf('return %s;', $expressionLanguage->compile('foo?.[bar?.["baz"]] ?? "default"', ['foo', 'bar'])));
    }

    #[DataProvider('provideNullSafeArrayCoalescingValues')]
    public function testNullSafeArrayCoalescingPreservesNonNullValues(string $expression, mixed $foo, mixed $expected)
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->assertSame($expected, $expressionLanguage->evaluate($expression, ['foo' => $foo]));
        $this->assertSame($expected, eval(\sprintf('return %s;', $expressionLanguage->compile($expression, ['foo']))));
    }

    public static function provideNullSafeArrayCoalescingValues(): iterable
    {
        $arrayAccess = new class implements \ArrayAccess {
            public function offsetExists(mixed $offset): bool
            {
                return 'bar' === $offset;
            }

            public function offsetGet(mixed $offset): mixed
            {
                if ('bar' !== $offset) {
                    throw new \OutOfBoundsException('Missing key.');
                }

                return false;
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };

        yield ['foo?.["bar"] ?? "default"', ['bar' => 'value'], 'value'];
        yield ['foo?.["bar"] ?? "default"', ['bar' => false], false];
        yield ['foo?.["bar"] ?? "default"', ['bar' => 0], 0];
        yield ['foo?.["bar"] ?? "default"', ['bar' => ''], ''];
        yield ['foo?.["bar"] ?? "default"', $arrayAccess, false];
        yield ['foo?.[0] ?? "default"', 'foo', 'f'];
    }

    #[DataProvider('provideInvalidNullCoalescingMethodCalls')]
    public function testNullCoalescingEvaluateDoesNotShortCircuitMethodCalls(string $expression, mixed $foo, string $expectedMessage)
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($expectedMessage);

        $expressionLanguage->evaluate($expression, ['foo' => $foo]);
    }

    #[DataProvider('provideInvalidNullCoalescingMethodCalls')]
    public function testNullCoalescingCompileDoesNotShortCircuitMethodCalls(string $expression, mixed $foo, string $expectedMessage)
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->expectException(\ErrorException::class);

        set_error_handler(static fn (int $errno, string $errstr) => throw new \ErrorException($errstr, 0, $errno));
        try {
            eval(\sprintf('return %s;', $expressionLanguage->compile($expression, ['foo'])));
        } finally {
            restore_error_handler();
        }
    }

    public static function provideInvalidNullCoalescingMethodCalls(): iterable
    {
        yield ['foo.bar.baz() ?? "default"', null, 'Unable to get property "bar" of non-object "foo".'];
        yield ['foo.bar.baz().qux ?? "default"', null, 'Unable to get property "bar" of non-object "foo".'];
        yield ['foo.bar.baz.qux() ?? "default"', (object) ['bar' => null], 'Unable to get property "baz" of non-object "foo.bar".'];
        yield ['foo?.bar.baz.qux() ?? "default"', (object) ['bar' => null], 'Unable to get property "baz" of non-object "foo?.bar".'];
        yield ['foo.bar?.baz() ?? "default"', null, 'Unable to get property "bar" of non-object "foo".'];
    }

    public function testNullCoalescingDoesNotCoalesceArrayKeyExpression()
    {
        $expressionLanguage = new ExpressionLanguage();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get property "baz" of non-object "bar".');

        $expressionLanguage->evaluate('foo[bar.baz] ?? "default"', ['foo' => ['a' => 1], 'bar' => null]);
    }

    public static function provideNullCoalescing()
    {
        $foo = new class extends \stdClass {
            public function bar()
            {
                return null;
            }
        };
        $strictArrayAccess = new class implements \ArrayAccess {
            public function offsetExists(mixed $offset): bool
            {
                return false;
            }

            public function offsetGet(mixed $offset): mixed
            {
                throw new \OutOfBoundsException('Missing key.');
            }

            public function offsetSet(mixed $offset, mixed $value): void
            {
            }

            public function offsetUnset(mixed $offset): void
            {
            }
        };

        yield ['bar ?? "default"', null];
        yield ['foo.bar ?? "default"', null];
        yield ['foo.bar.baz ?? "default"', null];
        yield ['foo.bar[0] ?? "default"', null];
        yield ['foo?.bar.baz() ?? "default"', null];
        yield ['foo.bar.baz ?? "default"', (object) ['bar' => null]];
        yield ['foo.bar ?? foo.baz ?? "default"', null];
        yield ['foo[0] ?? "default"', []];
        yield ['foo["bar"] ?? "default"', ['bar' => null]];
        yield ['foo["baz"] ?? "default"', ['bar' => null]];
        yield ['foo["bar"]["baz"] ?? "default"', ['bar' => null]];
        yield ['foo["bar"].baz ?? "default"', ['bar' => null]];
        yield ['foo.bar().baz ?? "default"', $foo];
        yield ['foo.bar.baz.bam ?? "default"', (object) ['bar' => null]];
        yield ['foo?.bar?.baz?.qux ?? "default"', (object) ['bar' => null]];
        yield ['foo[123][456][789] ?? "default"', [123 => []]];
        yield ['foo.bar ?? "default"', 'foo'];
        yield ['foo.bar ?? "default"', 123];
        yield ['foo.bar.baz ?? "default"', (object) ['bar' => 'foo']];
        yield ['foo["bar"] ?? "default"', 'foo'];
        yield ['foo[0] ?? "default"', 123];
        yield ['foo[0]["bar"] ?? "default"', ['foo']];
        yield ['foo?.["bar"] ?? "default"', null];
        yield ['foo?.["bar"] ?? "default"', []];
        yield ['foo?.["bar"] ?? "default"', ['other' => 1]];
        yield ['foo?.["bar"] ?? "default"', ['bar' => null]];
        yield ['foo?.["bar"] ?? "default"', 'foo'];
        yield ['foo?.[0] ?? "default"', 123];
        yield ['foo?.["bar"] ?? "default"', $strictArrayAccess];
        yield ['foo?.["bar"]?.["baz"] ?? "default"', []];
        yield ['foo?.["bar"]?.["baz"] ?? "default"', ['bar' => []]];
        yield ['foo?.["bar"]?.["baz"] ?? "default"', ['bar' => null]];
        yield ['foo?.["bar"].baz ?? "default"', []];
        yield ['foo?.["bar"]["baz"] ?? "default"', []];
        yield ['foo?.["bar"].baz() ?? "default"', null];
        yield ['foo[0]?.["bar"] ?? "default"', []];
        yield ['foo.bar?.["baz"] ?? "default"', null];
        yield ['foo.bar?.["baz"] ?? "default"', (object) []];
        yield ['foo.bar?.["baz"] ?? "default"', 'foo'];
    }

    #[DataProvider('getRegisterCallbacks')]
    public function testRegisterAfterCompile($registerCallback)
    {
        $this->expectException(LogicException::class);
        $el = new ExpressionLanguage();
        $el->compile('1 + 1');
        $registerCallback($el);
    }

    public static function validCommentProvider()
    {
        yield ['1 /* comment */ + 1'];
        yield ['1 /* /* comment with spaces */'];
        yield ['1 /** extra stars **/ + 1'];
        yield ["/* multi\nline */ 'foo'"];
    }

    #[DataProvider('validCommentProvider')]
    public function testLintAllowsComments($expression)
    {
        $el = new ExpressionLanguage();
        $el->lint($expression, []);

        $this->expectNotToPerformAssertions();
    }

    public static function invalidCommentProvider()
    {
        yield ['1 + no start */'];
        yield ['1 /* no closing'];
        yield ['1 /* double closing */ */'];
    }

    #[DataProvider('invalidCommentProvider')]
    public function testLintThrowsOnInvalidComments($expression)
    {
        $el = new ExpressionLanguage();

        $this->expectException(SyntaxError::class);
        $el->lint($expression, []);
    }

    public function testLintDoesntThrowOnValidExpression()
    {
        $el = new ExpressionLanguage();
        $el->lint('1 + 1', []);

        $this->expectNotToPerformAssertions();
    }

    public function testLintThrowsOnInvalidExpression()
    {
        $el = new ExpressionLanguage();

        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Unexpected end of expression around position 6 for expression `node.`.');

        $el->lint('node.', ['node']);
    }

    public function testCommentsIgnored()
    {
        $expressionLanguage = new ExpressionLanguage();
        $this->assertSame(3, $expressionLanguage->evaluate('1 /* foo */ + 2'));
        $this->assertSame('(1 + 2)', $expressionLanguage->compile('1 /* foo */ + 2'));
    }

    public static function getRegisterCallbacks()
    {
        return [
            [
                static function (ExpressionLanguage $el) {
                    $el->register('fn', static function () {}, static function () {});
                },
            ],
            [
                static function (ExpressionLanguage $el) {
                    $el->addFunction(new ExpressionFunction('fn', static function () {}, static function () {}));
                },
            ],
            [
                static function (ExpressionLanguage $el) {
                    $el->registerProvider(new TestProvider());
                },
            ],
        ];
    }

    public function testParseDoesNotReuseAnExpressionParsedWithOtherFlags()
    {
        $expressionLanguage = new ExpressionLanguage();
        $expressionLanguage->parse('a + 1', [], Parser::IGNORE_UNKNOWN_VARIABLES);

        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Variable "a" is not valid around position 1 for expression `a + 1`.');

        $expressionLanguage->parse('a + 1', []);
    }

    public function testParseAlreadyParsedExpressionReturnsSameObject()
    {
        $el = new ExpressionLanguage();
        $parsed = $el->parse('1 + 1', []);
        $this->assertSame($parsed, $el->parse($parsed, []));
    }

    public function testCountFunction()
    {
        $language = new ExpressionLanguage();
        $this->assertSame(3, $language->evaluate('count([1, 2, 3])'));
        $this->assertSame(0, $language->evaluate('count([])'));
    }

    /**
     * @param class-string<ExceptionInterface> $class
     */
    #[DataProvider('provideFailingExpressions')]
    public function testEvaluateThrowsAnExceptionOfTheComponent(string $expression, array $values, string $class)
    {
        $expressionLanguage = new ExpressionLanguage(null, [new ConstantFunctionProvider(['PHP_VERSION'])]);

        try {
            $expressionLanguage->evaluate($expression, $values);
            $this->fail('An exception should have been thrown.');
        } catch (ExceptionInterface $e) {
            $this->assertSame($class, $e::class);
        }
    }

    public static function provideFailingExpressions(): iterable
    {
        yield 'syntax' => ['1 +', [], SyntaxError::class];
        yield 'unknown variable' => ['foo', [], SyntaxError::class];
        yield 'invalid regexp' => ['"a" matches foo', ['foo' => 'not a regexp'], SyntaxError::class];
        yield 'property of non-object' => ['foo.bar', ['foo' => null], RuntimeException::class];
        yield 'method of non-object' => ['foo.bar()', ['foo' => null], RuntimeException::class];
        yield 'undefined method' => ['foo.bar()', ['foo' => new \stdClass()], RuntimeException::class];
        yield 'item of non-array' => ['foo["bar"]', ['foo' => null], RuntimeException::class];
        yield 'not allowed constant' => ['constant("E_ALL")', [], RuntimeException::class];
        yield 'not allowed enum case' => ['enum("E_ALL")', [], RuntimeException::class];
        yield 'not an enum case' => ['enum("PHP_VERSION")', [], TypeError::class];
        yield 'division by zero' => ['1 / 0', [], DivisionByZeroError::class];
        yield 'modulo by zero' => ['1 % 0', [], DivisionByZeroError::class];
    }

    #[DataProvider('provideDumpedExpressions')]
    public function testDumpedExpressionEvaluatesTheSame(string $expression)
    {
        $el = new ExpressionLanguage();
        $values = ['a' => 1, 'b' => 2, 'm' => 'v', 'n' => null, 'f' => false, 'obj' => (object) ['foo' => 'bar']];

        $dump = $el->parse($expression, array_keys($values))->getNodes()->dump();

        $this->assertSame($el->evaluate($expression, $values), $el->evaluate($dump, $values));
        $this->assertSame($dump, $el->parse($dump, array_keys($values))->getNodes()->dump());
    }

    public static function provideDumpedExpressions(): iterable
    {
        yield ['(m ?? a) ~ "s"'];
        yield ['(m ?? f) ? 1 : 2'];
        yield ['-(n ?? 3)'];
        yield ['(n ?? a) * 2 + b'];
        yield ['(n ?? obj).foo'];
        yield ['max(n ?? a, (n ?? b) * 2)'];
        yield ['n ?? a ?? b'];
        yield ['obj?.foo ?? n'];
        yield ['(null)?.foo ?? m'];
        yield ['a - (b - a) * -(a ** b ** 2)'];
        yield ['not (f or a > b) and a in [1, 2]'];
        yield ['(f ? a : b) ~ (f ?: m)'];
        yield ['{(m ~ "k"): [a, -b], "x": obj.foo}["vk"][1]'];
        yield ['"a\tb\nc\rd\ve\ff" ~ m'];
        yield ['0.30000000000000004 - 0.3'];
        yield ['1e3 === 1000'];
    }
}
