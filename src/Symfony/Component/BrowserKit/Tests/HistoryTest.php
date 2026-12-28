<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\BrowserKit\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\Exception\LogicException;
use Symfony\Component\BrowserKit\History;
use Symfony\Component\BrowserKit\Request;

class HistoryTest extends TestCase
{
    public function testAdd()
    {
        $history = new History();
        $history->add(new Request('http://www.example1.com/', 'get'));
        $this->assertSame('http://www.example1.com/', $history->current()->getUri(), '->add() adds a request to the history');

        $history->add(new Request('http://www.example2.com/', 'get'));
        $this->assertSame('http://www.example2.com/', $history->current()->getUri(), '->add() adds a request to the history');

        $history->add(new Request('http://www.example3.com/', 'get'));
        $history->back();
        $history->add(new Request('http://www.example4.com/', 'get'));
        $this->assertSame('http://www.example4.com/', $history->current()->getUri(), '->add() adds a request to the history');

        $history->back();
        $this->assertSame('http://www.example2.com/', $history->current()->getUri(), '->add() adds a request to the history');
    }

    public function testClearIsEmpty()
    {
        $history = new History();
        $history->add(new Request('http://www.example.com/', 'get'));

        $this->assertFalse($history->isEmpty(), '->isEmpty() returns false if the history is not empty');

        $history->clear();

        $this->assertTrue($history->isEmpty());

        $this->expectException(LogicException::class);

        $history->current();
    }

    public function testCurrentOnEmptyHistory()
    {
        $history = new History();

        $this->expectException(LogicException::class);

        $history->current();
    }

    public function testBackOnFirstPage()
    {
        $history = new History();
        $history->add(new Request('http://www.example.com/', 'GET'));

        $this->expectException(LogicException::class);

        $history->back();
    }

    public function testForwardOnLastPage()
    {
        $history = new History();
        $history->add(new Request('http://www.example.com/', 'GET'));

        $this->expectException(LogicException::class);

        $history->forward();
    }

    public function testBackAndForwardReturnTheCurrentRequest()
    {
        $history = new History();
        $first = new Request('http://www.example.com/first', 'GET');
        $second = new Request('http://www.example.com/second', 'POST');
        $history->add($first);
        $history->add($second);

        $this->assertEquals($first, $history->back());
        $this->assertEquals($first, $history->current());
        $this->assertTrue($history->isFirstPage());
        $this->assertFalse($history->isLastPage());

        $this->assertEquals($second, $history->forward());
        $this->assertEquals($second, $history->current());
        $this->assertFalse($history->isFirstPage());
        $this->assertTrue($history->isLastPage());
    }

    public function testIsFirstAndLastPage()
    {
        $history = new History();
        $history->add(new Request('http://www.example.com/', 'get'));

        $this->assertTrue($history->isLastPage());
        $this->assertTrue($history->isFirstPage());
    }
}
