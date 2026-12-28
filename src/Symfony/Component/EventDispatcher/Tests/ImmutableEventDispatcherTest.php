<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\EventDispatcher\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\EventDispatcher\ImmutableEventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class ImmutableEventDispatcherTest extends TestCase
{
    public function testDispatchDelegates()
    {
        $innerDispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher = new ImmutableEventDispatcher($innerDispatcher);

        $event = new Event();
        $resultEvent = new Event();

        $innerDispatcher->expects($this->once())
            ->method('dispatch')
            ->with($event, 'event')
            ->willReturn($resultEvent);

        $this->assertSame($resultEvent, $dispatcher->dispatch($event, 'event'));
    }

    public function testGetListenersDelegates()
    {
        $innerDispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher = new ImmutableEventDispatcher($innerDispatcher);

        $innerDispatcher->expects($this->once())
            ->method('getListeners')
            ->with('event')
            ->willReturn(['result']);

        $this->assertSame(['result'], $dispatcher->getListeners('event'));
    }

    public function testHasListenersDelegates()
    {
        $innerDispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher = new ImmutableEventDispatcher($innerDispatcher);

        $innerDispatcher->expects($this->once())
            ->method('hasListeners')
            ->with('event')
            ->willReturn(true);

        $this->assertTrue($dispatcher->hasListeners('event'));
    }

    public function testListenerPriorityIsSpecificToEachEvent()
    {
        $innerDispatcher = new EventDispatcher();
        $dispatcher = new ImmutableEventDispatcher($innerDispatcher);
        $listener = static function () {};
        $innerDispatcher->addListener('before', $listener);
        $innerDispatcher->addListener('after', $listener, -10);

        $this->assertSame(0, $dispatcher->getListenerPriority('before', $listener));
        $this->assertSame(-10, $dispatcher->getListenerPriority('after', $listener));

        $innerDispatcher->removeListener('before', $listener);

        $this->assertNull($dispatcher->getListenerPriority('before', $listener));
        $this->assertSame(-10, $dispatcher->getListenerPriority('after', $listener));
    }

    public function testListenerListReflectsChangesToTheInnerDispatcher()
    {
        $innerDispatcher = new EventDispatcher();
        $dispatcher = new ImmutableEventDispatcher($innerDispatcher);
        $listener = static function () {};

        $this->assertFalse($dispatcher->hasListeners());

        $innerDispatcher->addListener('event', $listener);

        $this->assertTrue($dispatcher->hasListeners());
        $this->assertSame(['event' => [$listener]], $dispatcher->getListeners());

        $innerDispatcher->removeListener('event', $listener);

        $this->assertFalse($dispatcher->hasListeners());
        $this->assertSame([], $dispatcher->getListeners());
    }

    public function testAddListenerDisallowed()
    {
        $dispatcher = new ImmutableEventDispatcher(new EventDispatcher());

        $this->expectException(\BadMethodCallException::class);
        $dispatcher->addListener('event', static fn () => 'foo');
    }

    public function testAddSubscriberDisallowed()
    {
        $dispatcher = new ImmutableEventDispatcher(new EventDispatcher());

        $this->expectException(\BadMethodCallException::class);
        $subscriber = $this->createStub(EventSubscriberInterface::class);

        $dispatcher->addSubscriber($subscriber);
    }

    public function testRemoveListenerDisallowed()
    {
        $dispatcher = new ImmutableEventDispatcher(new EventDispatcher());

        $this->expectException(\BadMethodCallException::class);
        $dispatcher->removeListener('event', static fn () => 'foo');
    }

    public function testRemoveSubscriberDisallowed()
    {
        $dispatcher = new ImmutableEventDispatcher(new EventDispatcher());

        $this->expectException(\BadMethodCallException::class);
        $subscriber = $this->createStub(EventSubscriberInterface::class);

        $dispatcher->removeSubscriber($subscriber);
    }
}
