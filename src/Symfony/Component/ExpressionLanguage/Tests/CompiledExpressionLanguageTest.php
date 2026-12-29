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
use PHPUnit\Framework\TestCase;
use Symfony\Component\ExpressionLanguage\CompiledExpressionLanguage;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\Parser;
use Symfony\Component\ExpressionLanguage\SyntaxError;

class CompiledExpressionLanguageTest extends TestCase
{
    private array $compiledFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->compiledFiles as $file) {
            @unlink($file);
        }
    }

    #[DataProvider('provideCompiledExpressions')]
    public function testEvaluateCompiledExpression(string $expression, array $values, mixed $expected)
    {
        $file = $this->dumpCompiled([$expression]);

        $this->assertSame($expected, self::createLanguage($file)->evaluate($expression, $values));
    }

    public static function provideCompiledExpressions(): iterable
    {
        $object = new class {
            public int $count = 3;

            public function add(int $value): int
            {
                return $this->count + $value;
            }
        };

        yield ['twice(a) + b', ['a' => 1, 'b' => 2], 4];
        yield ['twice(this.count)', ['this' => $object], 6];
        yield ['twice(this.add(1))', ['this' => $object], 8];
        yield ['twice(missing ?? 4)', [], 8];
        yield ['twice(list[1])', ['list' => [1, 5]], 10];
        yield ['twice(foo?.count ?? 1)', ['foo' => null], 2];
        yield ['twice(count(list))', ['list' => [1, 5]], 4];
        yield ['twice(a) ~ values', ['a' => 1, 'values' => 'c'], '2c'];
        yield ['twice(1) ~ evaluated()', [], '2evaluated'];
        yield ['twice(arg("a")) ~ values ~ functions', ['a' => 2, 'values' => 'b', 'functions' => 'c'], '4bc'];
        yield ['decrement(a) * 2', ['a' => 5], 8];
        yield ['not decrement(a)', ['a' => 1], true];
        yield ['false and (1 / twice(a))', ['a' => 0], false];
        yield ['true or (1 / twice(a))', ['a' => 0], true];
        yield ['a == 0 ? 42 : 1 / twice(a)', ['a' => 0], 42];
        yield ['a ?? (1 / twice(a))', ['a' => 0], 0];
        yield ['GLOBALS + 1', ['GLOBALS' => 41], 42];
        yield ['GLOBALS + GLOBALS_', ['GLOBALS' => 2, 'GLOBALS_' => 3], 5];
    }

    public function testEvaluateCompiledExpressionDoesNotOverwriteSuperglobals()
    {
        $expressions = ['_GET', '_POST', '_SERVER', '_COOKIE', '_ENV', '_FILES', '_REQUEST', '_SESSION'];
        $file = $this->dumpCompiled($expressions);
        $language = self::createLanguage($file);

        $originals = [
            '_GET' => $_GET,
            '_POST' => $_POST,
            '_SERVER' => $_SERVER,
            '_COOKIE' => $_COOKIE,
            '_ENV' => $_ENV,
            '_FILES' => $_FILES,
            '_REQUEST' => $_REQUEST,
        ];
        $hadSession = isset($_SESSION);
        $originalSession = $hadSession ? $_SESSION : null;

        try {
            foreach ($expressions as $name) {
                $value = ['compiled_probe' => $name];
                $this->assertSame($value, $language->evaluate($name, [$name => $value]));
            }

            $this->assertSame($originals['_GET'], $_GET);
            $this->assertSame($originals['_POST'], $_POST);
            $this->assertSame($originals['_SERVER'], $_SERVER);
            $this->assertSame($originals['_COOKIE'], $_COOKIE);
            $this->assertSame($originals['_ENV'], $_ENV);
            $this->assertSame($originals['_FILES'], $_FILES);
            $this->assertSame($originals['_REQUEST'], $_REQUEST);
            $this->assertSame($hadSession, isset($_SESSION));
            if ($hadSession) {
                $this->assertSame($originalSession, $_SESSION);
            }
        } finally {
            $_GET = $originals['_GET'];
            $_POST = $originals['_POST'];
            $_SERVER = $originals['_SERVER'];
            $_COOKIE = $originals['_COOKIE'];
            $_ENV = $originals['_ENV'];
            $_FILES = $originals['_FILES'];
            $_REQUEST = $originals['_REQUEST'];
            if ($hadSession) {
                $_SESSION = $originalSession;
            } else {
                unset($_SESSION);
            }
        }
    }

    public function testEvaluateCompiledExpressionFailsLikeTheEvaluatedOne()
    {
        $file = $this->dumpCompiled(['not foo.locked', 'foo["locked"]']);
        $expressionLanguage = self::createLanguage($file);

        try {
            $expressionLanguage->evaluate('not foo.locked', ['foo' => null]);
            $this->fail('An exception should have been thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to get property "locked" of non-object "foo".', $e->getMessage());
        }

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get an item of non-array "foo".');

        $expressionLanguage->evaluate('foo["locked"]', ['foo' => null]);
    }

    public function testEvaluateCompiledExpressionDoesNotCallMethodsAndFunctionsTwice()
    {
        $file = $this->dumpCompiled(['counter.tick() * 2', 'arg("counter").tick() * 2']);
        $expressionLanguage = self::createLanguage($file);
        $counter = new class {
            public int $calls = 0;

            public function tick(): string|int
            {
                return 1 === ++$this->calls ? 'a' : 3;
            }
        };

        foreach (['counter.tick() * 2', 'arg("counter").tick() * 2'] as $expression) {
            $counter->calls = 0;

            try {
                $expressionLanguage->evaluate($expression, ['counter' => $counter]);
                $this->fail('An exception should have been thrown.');
            } catch (\TypeError $e) {
                $this->assertSame('Unsupported operand types: string * int', $e->getMessage());
            }

            $this->assertSame(1, $counter->calls);
        }
    }

    public function testEvaluateCompiledExpressionReportsDeprecationsWithoutThrowing()
    {
        $file = $this->dumpCompiled(['lower(foo)']);

        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations) {
            $deprecations[] = $message;

            return true;
        }, \E_DEPRECATED);

        try {
            $this->assertSame('', self::createLanguage($file)->evaluate('lower(foo)', ['foo' => null]));
        } finally {
            restore_error_handler();
        }

        $this->assertSame(['strtolower(): Passing null to parameter #1 ($string) of type string is deprecated'], $deprecations);
    }

    public function testEvaluateCompiledExpressionDoesNotCatchErrorsOfTheCode()
    {
        $file = $this->dumpCompiled(['foo.lock()']);
        $foo = new class {
            public int $calls = 0;

            public function lock(): bool
            {
                ++$this->calls;
                trigger_error('Locked twice.', \E_USER_WARNING);

                throw new \DomainException('Already locked.');
            }
        };

        $warnings = [];
        set_error_handler(static function (int $type, string $message) use (&$warnings) {
            $warnings[] = $message;

            return true;
        });

        try {
            self::createLanguage($file)->evaluate('foo.lock()', ['foo' => $foo]);
            $this->fail('An exception should have been thrown.');
        } catch (\DomainException $e) {
            $this->assertSame('Already locked.', $e->getMessage());
        } finally {
            restore_error_handler();
        }

        $this->assertSame(1, $foo->calls);
        $this->assertSame(['Locked twice.'], $warnings);
    }

    public function testEvaluateCompiledExpressionWithMissingVariable()
    {
        $file = $this->dumpCompiled(['twice(a)']);

        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('Variable "a" is not valid around position 7 for expression `twice(a)`.');

        self::createLanguage($file)->evaluate('twice(a)', ['b' => 1]);
    }

    #[DataProvider('provideLintCases')]
    public function testLintCompiledExpression(string $expression, array $names, int $flags = 0)
    {
        $file = $this->dumpCompiled([$expression]);

        try {
            self::createLanguage()->lint($expression, $names, $flags);
            $expected = null;
        } catch (SyntaxError $e) {
            $expected = $e->getMessage();
        }

        try {
            self::createLanguage($file)->lint($expression, $names, $flags);
            $actual = null;
        } catch (SyntaxError $e) {
            $actual = $e->getMessage();
        }

        $this->assertSame($expected, $actual);
    }

    public static function provideLintCases(): iterable
    {
        yield ['a + b', ['a', 'b']];
        yield ['a + b', ['a']];
        yield ['b + a + b', []];
        yield ['a ?? 1', []];
        yield ['a ?? b', ['c']];
        yield ['a ?? 1 + a', []];
        yield ['a ?? b + a', []];
        yield ['a ?? b + a', ['b']];
        yield ['a.b ?? 1', []];
        yield ['a + b', [], Parser::IGNORE_UNKNOWN_VARIABLES];
        yield ['twice(a)', ['a'], Parser::IGNORE_UNKNOWN_FUNCTIONS];
        yield ['this.count', ['this']];
        yield ['this.count', ['thus']];
        yield ['a', ['b' => 'a']];
    }

    public function testLintDoesNotParseCompiledExpressions()
    {
        $file = $this->dumpCompiled(['twice(a)']);

        (new CompiledExpressionLanguage(new ExpressionLanguage(), $file))->lint('twice(a)', ['a']);

        $this->expectException(SyntaxError::class);
        $this->expectExceptionMessage('The function "twice" does not exist around position 1 for expression `twice(a)`.');

        (new ExpressionLanguage())->lint('twice(a)', ['a']);
    }

    public function testDumpCompiledSkipsExpressionsThatCannotBeCompiled()
    {
        $file = $this->dumpCompiled(['twice(', 'evaluated()', 'self()', 'server()', 'twice(1)']);
        $code = file_get_contents($file);

        $this->assertStringContainsString("'evaluated()'", $code);
        $this->assertStringNotContainsString("'self()'", $code);
        $this->assertStringNotContainsString("'server()'", $code);
        $this->assertStringContainsString("'twice(1)'", $code);

        $expressionLanguage = self::createLanguage($file);
        $this->assertSame('evaluated', $expressionLanguage->evaluate('evaluated()'));
        $this->assertSame('evaluated', $expressionLanguage->evaluate('self()'));
        $this->assertSame('evaluated', $expressionLanguage->evaluate('server()'));
        $this->assertSame(2, $expressionLanguage->evaluate('twice(1)'));

        $this->expectException(SyntaxError::class);
        $expressionLanguage->evaluate('twice(');
    }

    public function testDumpCompiledNestedShortTernaries()
    {
        $expression = str_repeat('(', 24).'this'.str_repeat(' ?: b)', 24);

        $start = hrtime(true);
        $file = $this->dumpCompiled([$expression]);
        $elapsed = (hrtime(true) - $start) / 1e9;

        $this->assertLessThan(1, $elapsed, \sprintf('Dumping nested short ternaries took %.3fs.', $elapsed));
        $this->assertStringContainsString(var_export($expression, true), file_get_contents($file));
        $this->assertSame(3, self::createLanguage($file)->evaluate($expression, ['this' => 0, 'b' => 3]));
    }

    public function testCompiledExpressionsCanBeLoadedTwice()
    {
        $file = $this->dumpCompiled(['twice(2)']);

        $this->assertSame(4, self::createLanguage($file)->evaluate('twice(2)'));
        $this->assertSame(4, self::createLanguage($file)->evaluate('twice(2)'));
    }

    public function testEvaluateCompiledExpressionLoadedFromAnotherFileFailsLikeTheEvaluatedOne()
    {
        $file = $this->dumpCompiled(['not bar.locked']);
        $otherFile = $this->dumpCompiled(['not bar.locked']);

        $this->assertFalse(self::createLanguage($file)->evaluate('not bar.locked', ['bar' => new class {
            public bool $locked = true;
        }]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unable to get property "locked" of non-object "bar".');

        self::createLanguage($otherFile)->evaluate('not bar.locked', ['bar' => null]);
    }

    public function testMissingCompiledExpressionsFile()
    {
        $expressionLanguage = new CompiledExpressionLanguage(new ExpressionLanguage(), sys_get_temp_dir().'/does-not-exist/compiled.php');

        $this->assertSame(2, $expressionLanguage->evaluate('1 + 1'));
    }

    public function testEvaluateDoesNotInitializeTheDecoratedExpressionLanguage()
    {
        $file = $this->dumpCompiled(['a + 1']);
        $expressionLanguage = (new \ReflectionClass(ExpressionLanguage::class))->newLazyGhost(static fn () => throw new \LogicException('The decorated expression language should not be initialized.'));

        $this->assertSame(3, (new CompiledExpressionLanguage($expressionLanguage, $file))->evaluate('a + 1', ['a' => 2]));
    }

    public function testDelegatesToTheDecoratedExpressionLanguage()
    {
        $expressionLanguage = new ExpressionLanguage();
        $compiledExpressionLanguage = new CompiledExpressionLanguage($expressionLanguage);
        $compiledExpressionLanguage->addFunction(new ExpressionFunction('triple', static fn ($value) => \sprintf('(%s * 3)', $value), static fn (array $values, $value) => $value * 3));

        $this->assertSame(6, $expressionLanguage->evaluate('triple(2)'));
        $this->assertSame(6, $compiledExpressionLanguage->evaluate('triple(2)'));
        $this->assertSame('(2 * 3)', $compiledExpressionLanguage->compile('triple(2)'));
        $this->assertEquals($expressionLanguage->parse('triple(a)', ['a']), $compiledExpressionLanguage->parse('triple(a)', ['a']));
    }

    private function dumpCompiled(array $expressions): string
    {
        $this->compiledFiles[] = $file = tempnam(sys_get_temp_dir(), 'sf_compiled_expressions_');
        file_put_contents($file, self::createLanguage()->dumpCompiled($expressions));

        return $file;
    }

    private static function createLanguage(?string $compiledExpressionsFile = null): CompiledExpressionLanguage
    {
        $expressionLanguage = new ExpressionLanguage();
        $expressionLanguage->addFunction(new ExpressionFunction('twice', static fn ($value) => \sprintf('(%s * 2)', $value), static fn () => throw new \LogicException('The expression was not compiled.')));
        $expressionLanguage->addFunction(new ExpressionFunction('decrement', static fn ($value) => \sprintf('%s - 1', $value), static fn () => throw new \LogicException('The expression was not compiled.')));
        $expressionLanguage->addFunction(new ExpressionFunction('evaluated', static fn () => throw new \LogicException('Cannot be compiled.'), static fn () => 'evaluated'));
        $expressionLanguage->addFunction(new ExpressionFunction('self', static fn () => '$this', static fn () => 'evaluated'));
        $expressionLanguage->addFunction(new ExpressionFunction('server', static fn () => '$_SERVER', static fn () => 'evaluated'));
        $expressionLanguage->addFunction(new ExpressionFunction('arg', static fn () => throw new \LogicException('Cannot be compiled.'), static fn (array $values, string $name) => $values[$name]));
        $expressionLanguage->addFunction(ExpressionFunction::fromPhp('strtolower', 'lower'));

        return new CompiledExpressionLanguage($expressionLanguage, $compiledExpressionsFile);
    }
}
