<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class RequestStackTest extends TestCase
{
    public function testConstructorUsesTheOrderOfRequestsRegardlessOfArrayKeys()
    {
        $mainRequest = Request::create('/main');
        $subRequest = Request::create('/sub');
        $requestStack = new RequestStack([5 => $mainRequest, 2 => $subRequest]);

        $this->assertSame($mainRequest, $requestStack->getMainRequest());
        $this->assertSame($mainRequest, $requestStack->getParentRequest());
        $this->assertSame($subRequest, $requestStack->getCurrentRequest());
    }

    public function testGetCurrentRequest()
    {
        $requestStack = new RequestStack();
        $this->assertNull($requestStack->getCurrentRequest());

        $request = Request::create('/foo');

        $requestStack->push($request);
        $this->assertSame($request, $requestStack->getCurrentRequest());

        $this->assertSame($request, $requestStack->pop());
        $this->assertNull($requestStack->getCurrentRequest());

        $this->assertNull($requestStack->pop());
    }

    public function testPopRestoresThePreviousRequestAndItsParent()
    {
        $mainRequest = Request::create('/main');
        $subRequest = Request::create('/sub');
        $nestedRequest = Request::create('/nested');
        $requestStack = new RequestStack([$mainRequest, $subRequest, $nestedRequest]);

        $this->assertSame($nestedRequest, $requestStack->pop());
        $this->assertSame($subRequest, $requestStack->getCurrentRequest());
        $this->assertSame($mainRequest, $requestStack->getParentRequest());
    }

    public function testGetSessionFollowsTheCurrentRequest()
    {
        $mainRequest = Request::create('/main');
        $mainRequest->setSession($mainSession = $this->createStub(SessionInterface::class));
        $subRequest = Request::create('/sub');
        $subRequest->setSession($subSession = $this->createStub(SessionInterface::class));
        $requestStack = new RequestStack([$mainRequest, $subRequest]);

        $this->assertSame($subSession, $requestStack->getSession());

        $requestStack->pop();

        $this->assertSame($mainSession, $requestStack->getSession());
    }

    public function testGetSessionDoesNotFallBackToTheParentRequest()
    {
        $mainRequest = Request::create('/main');
        $mainRequest->setSession($this->createStub(SessionInterface::class));
        $requestStack = new RequestStack([$mainRequest, Request::create('/sub')]);

        $this->expectException(SessionNotFoundException::class);

        $requestStack->getSession();
    }

    public function testGetSessionOnEmptyStack()
    {
        $requestStack = new RequestStack();
        $this->expectException(SessionNotFoundException::class);

        $requestStack->getSession();
    }

    public function testGetMainRequest()
    {
        $requestStack = new RequestStack();
        $this->assertNull($requestStack->getMainRequest());

        $mainRequest = Request::create('/foo');
        $subRequest = Request::create('/bar');

        $requestStack->push($mainRequest);
        $requestStack->push($subRequest);

        $this->assertSame($mainRequest, $requestStack->getMainRequest());
    }

    public function testGetParentRequest()
    {
        $requestStack = new RequestStack();
        $this->assertNull($requestStack->getParentRequest());

        $mainRequest = Request::create('/foo');

        $requestStack->push($mainRequest);
        $this->assertNull($requestStack->getParentRequest());

        $firstSubRequest = Request::create('/bar');

        $requestStack->push($firstSubRequest);
        $this->assertSame($mainRequest, $requestStack->getParentRequest());

        $secondSubRequest = Request::create('/baz');

        $requestStack->push($secondSubRequest);
        $this->assertSame($firstSubRequest, $requestStack->getParentRequest());
    }

    public function testResetRequestFormats()
    {
        $requestStack = new RequestStack();

        $request = Request::create('/foo');
        $request->setFormat('foo', ['application/foo']);

        $this->assertSame(['application/foo'], $request->getMimeTypes('foo'));

        $requestStack->resetRequestFormats();

        $this->assertSame([], $request->getMimeTypes('foo'));
    }
}
