<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Tests\Formatter;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatterStyle;
use Symfony\Component\Console\Formatter\OutputFormatterStyleStack;

class OutputFormatterStyleStackTest extends TestCase
{
    public function testPush()
    {
        $stack = new OutputFormatterStyleStack();
        $stack->push($s1 = new OutputFormatterStyle('white', 'black'));
        $stack->push($s2 = new OutputFormatterStyle('yellow', 'blue'));

        $this->assertEquals($s2, $stack->getCurrent());

        $stack->push($s3 = new OutputFormatterStyle('green', 'red'));

        $this->assertEquals($s3, $stack->getCurrent());
    }

    public function testPop()
    {
        $stack = new OutputFormatterStyleStack();
        $stack->push($s1 = new OutputFormatterStyle('white', 'black'));
        $stack->push($s2 = new OutputFormatterStyle('yellow', 'blue'));

        $this->assertEquals($s2, $stack->pop());
        $this->assertEquals($s1, $stack->pop());
    }

    public function testPopEmpty()
    {
        $stack = new OutputFormatterStyleStack();
        $style = new OutputFormatterStyle();

        $this->assertEquals($style, $stack->pop());
    }

    public function testPopNotLast()
    {
        $stack = new OutputFormatterStyleStack();
        $stack->push($s1 = new OutputFormatterStyle('white', 'black'));
        $stack->push($s2 = new OutputFormatterStyle('yellow', 'blue'));
        $stack->push($s3 = new OutputFormatterStyle('green', 'red'));

        $this->assertEquals($s2, $stack->pop($s2));
        $this->assertEquals($s1, $stack->pop());
    }

    public function testResetRestoresCustomEmptyStyle()
    {
        $stack = new OutputFormatterStyleStack($empty = new OutputFormatterStyle('white'));
        $stack->push(new OutputFormatterStyle('red'));
        $stack->push(new OutputFormatterStyle('blue'));
        $stack->reset();

        $this->assertSame($empty, $stack->getCurrent());
        $this->assertSame($empty, $stack->pop());
    }

    public function testChangingEmptyStylePreservesActiveStyle()
    {
        $stack = new OutputFormatterStyleStack();
        $stack->push($active = new OutputFormatterStyle('red'));
        $stack->setEmptyStyle($empty = new OutputFormatterStyle('blue'));

        $this->assertSame($active, $stack->getCurrent());
        $stack->pop();
        $this->assertSame($empty, $stack->getCurrent());
    }

    public function testPopFindsInnermostEquivalentStyle()
    {
        $stack = new OutputFormatterStyleStack();
        $stack->push($outer = new OutputFormatterStyle('red'));
        $stack->push($inner = new OutputFormatterStyle('red'));

        $this->assertSame($inner, $stack->pop(new OutputFormatterStyle('red')));
        $this->assertSame($outer, $stack->getCurrent());
    }

    public function testInvalidPop()
    {
        $stack = new OutputFormatterStyleStack();
        $stack->push(new OutputFormatterStyle('white', 'black'));

        $this->expectException(\InvalidArgumentException::class);

        $stack->pop(new OutputFormatterStyle('yellow', 'blue'));
    }
}
