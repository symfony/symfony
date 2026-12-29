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

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\BrowserKit\Exception\LogicException;
use Symfony\Component\BrowserKit\History;
use Symfony\Component\BrowserKit\Request;

class HistoryTest extends TestCase
{
    #[TestWith([1])]
    #[TestWith([2])]
    public function testAddDiscardsAllForwardHistory(int $forwardPages)
    {
        $history = new History();
        $first = new Request('https://example.com/first', 'GET');
        $second = new Request('https://example.com/second', 'GET');
        $history->add($first);
        $this->assertEquals($first, $history->current());

        $history->add($second);
        $this->assertEquals($second, $history->current());

        for ($i = 0; $i < $forwardPages; ++$i) {
            $history->add(new Request('https://example.com/forward-'.$i, 'GET'));
        }
        for ($i = 0; $i < $forwardPages; ++$i) {
            $history->back();
        }

        $newPage = new Request('https://example.com/new', 'GET');
        $history->add($newPage);

        $this->assertEquals($newPage, $history->current());
        $this->assertTrue($history->isLastPage());
        $this->assertEquals($second, $history->back());
        $this->assertEquals($first, $history->back());
    }

    public function testClearRemovesBothBackAndForwardHistory()
    {
        $history = new History();
        $history->add(new Request('https://example.com/first', 'GET'));
        $history->add(new Request('https://example.com/second', 'GET'));
        $history->add(new Request('https://example.com/third', 'GET'));
        $history->back();
        $this->assertFalse($history->isEmpty());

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

    #[TestWith(['back'])]
    #[TestWith(['forward'])]
    public function testFailedNavigationKeepsTheCurrentRequest(string $action)
    {
        $history = new History();
        $request = new Request('https://example.com/', 'GET');
        $history->add($request);

        try {
            $history->$action();
            $this->fail('Navigating past the end of the history should throw.');
        } catch (LogicException) {
            $this->assertEquals($request, $history->current());
        }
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
