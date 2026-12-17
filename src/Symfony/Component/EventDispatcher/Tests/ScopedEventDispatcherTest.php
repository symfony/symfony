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

use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\ScopedEventDispatcher;
use Symfony\Contracts\EventDispatcher\Event;

class ScopedEventDispatcherTest extends EventDispatcherTest
{
    private EventDispatcher $parent;

    protected function createEventDispatcher()
    {
        return new ScopedEventDispatcher($this->parent = new EventDispatcher());
    }

    public function testTheParentIsNotMutated()
    {
        $dispatcher = $this->createEventDispatcher();
        $dispatcher->addListener('pre.foo', $listener = static function (): void {});
        $dispatcher->dispatch(new Event(), 'pre.foo');

        $this->assertSame([], $this->parent->getListeners());
        $this->assertFalse($this->parent->hasListeners('pre.foo'));
        $this->assertNull($this->parent->getListenerPriority('pre.foo', $listener));
    }

    public function testTheListenersOfTheParentAreCalled()
    {
        $dispatcher = $this->createEventDispatcher();
        $called = [];
        $this->parent->addListener('pre.foo', static function () use (&$called): void { $called[] = 'parent'; });
        $dispatcher->addListener('pre.foo', static function () use (&$called): void { $called[] = 'scoped'; });

        $dispatcher->dispatch(new Event(), 'pre.foo');
        $dispatcher->dispatch(new Event(), 'pre.foo');

        $this->assertSame(['parent', 'scoped', 'parent', 'scoped'], $called);
    }

    public function testTheListenersOfTheParentKeepTheirPriority()
    {
        $dispatcher = $this->createEventDispatcher();
        $called = [];
        $this->parent->addListener('pre.foo', static function () use (&$called): void { $called[] = 'high'; }, 10);
        $this->parent->addListener('pre.foo', static function () use (&$called): void { $called[] = 'low'; }, -10);
        $dispatcher->addListener('pre.foo', static function () use (&$called): void { $called[] = 'scoped'; });

        $dispatcher->dispatch(new Event(), 'pre.foo');

        $this->assertSame(['high', 'scoped', 'low'], $called);
    }

    public function testAListenerOfTheParentAddedTwiceKeepsItsOrder()
    {
        $dispatcher = $this->createEventDispatcher();
        $called = [];
        $this->parent->addListener('pre.foo', $twice = static function () use (&$called): void { $called[] = 'twice'; }, 10);
        $this->parent->addListener('pre.foo', static function () use (&$called): void { $called[] = 'once'; });
        $this->parent->addListener('pre.foo', $twice, -10);
        $dispatcher->addListener('pre.foo', static function () use (&$called): void { $called[] = 'scoped'; }, 5);

        $dispatcher->dispatch(new Event(), 'pre.foo');

        $this->assertSame(['twice', 'scoped', 'once', 'twice'], $called);
    }

    public function testAnEventNobodyWasAddedForIsDispatchedByTheParent()
    {
        $dispatcher = $this->createEventDispatcher();
        $dispatched = null;
        $this->parent->addListener('pre.foo', static function ($event, $eventName, $dispatcher) use (&$dispatched): void { $dispatched = $dispatcher; });

        $dispatcher->dispatch($event = new Event(), 'pre.foo');

        $this->assertSame($this->parent, $dispatched);
        $this->assertSame([], $dispatcher->getListeners('post.foo'));
    }

    public function testGetListeners()
    {
        $dispatcher = $this->createEventDispatcher();
        $this->parent->addListener('pre.foo', $fromParent = static function (): void {}, 10);
        $dispatcher->addListener('pre.foo', $scoped = static function (): void {});
        $dispatcher->addListener('post.foo', $other = static function (): void {});

        $this->assertSame([$fromParent, $scoped], $dispatcher->getListeners('pre.foo'));
        $this->assertSame(['pre.foo' => [$fromParent, $scoped], 'post.foo' => [$other]], $dispatcher->getListeners());
        $this->assertSame(10, $dispatcher->getListenerPriority('pre.foo', $fromParent));
        $this->assertSame(0, $dispatcher->getListenerPriority('pre.foo', $scoped));
        $this->assertTrue($dispatcher->hasListeners('pre.foo'));
        $this->assertTrue($dispatcher->hasListeners());
    }

    public function testRemoveAListenerOfTheParent()
    {
        $dispatcher = $this->createEventDispatcher();
        $called = [];
        $this->parent->addListener('pre.foo', $removed = static function () use (&$called): void { $called[] = 'removed'; });
        $this->parent->addListener('pre.foo', static function () use (&$called): void { $called[] = 'kept'; });

        $dispatcher->removeListener('pre.foo', $removed);
        $dispatcher->dispatch(new Event(), 'pre.foo');

        $this->assertSame(['kept'], $called);
        $this->assertNull($dispatcher->getListenerPriority('pre.foo', $removed));
        $this->assertCount(2, $this->parent->getListeners('pre.foo'));
    }

    public function testARemovedListenerOfTheParentIsNotCopiedBackByAddListener()
    {
        $dispatcher = $this->createEventDispatcher();
        $called = [];
        $this->parent->addListener('pre.foo', $removed = static function () use (&$called): void { $called[] = 'removed'; });

        $dispatcher->removeListener('pre.foo', $removed);
        $dispatcher->addListener('pre.foo', static function () use (&$called): void { $called[] = 'scoped'; });
        $dispatcher->dispatch(new Event(), 'pre.foo');

        $this->assertSame(['scoped'], $called);
    }

    public function testRemoveAllTheListenersOfAnEvent()
    {
        $dispatcher = $this->createEventDispatcher();
        $called = [];
        $this->parent->addListener('pre.foo', $fromParent = static function () use (&$called): void { $called[] = 'parent'; });
        $dispatcher->addListener('pre.foo', $scoped = static function () use (&$called): void { $called[] = 'scoped'; });
        $this->parent->addListener('post.foo', $other = static function (): void {});

        $dispatcher->removeListener('pre.foo', $fromParent);
        $dispatcher->removeListener('pre.foo', $scoped);
        $dispatcher->dispatch(new Event(), 'pre.foo');

        $this->assertSame([], $called);
        $this->assertSame([], $dispatcher->getListeners('pre.foo'));
        $this->assertSame(['post.foo' => [$other]], $dispatcher->getListeners());
        $this->assertNull($dispatcher->getListenerPriority('pre.foo', $fromParent));
        $this->assertFalse($dispatcher->hasListeners('pre.foo'));
        $this->assertTrue($dispatcher->hasListeners());

        $dispatcher->removeListener('post.foo', $other);

        $this->assertFalse($dispatcher->hasListeners());
        $this->assertTrue($this->parent->hasListeners('pre.foo'));
    }

    public function testRemoveASubscriberOfTheParent()
    {
        $dispatcher = $this->createEventDispatcher();
        $this->parent->addSubscriber($subscriber = new TestEventSubscriber());

        $dispatcher->removeSubscriber($subscriber);

        $this->assertFalse($dispatcher->hasListeners('pre.foo'));
        $this->assertFalse($dispatcher->hasListeners('post.foo'));
        $this->assertTrue($this->parent->hasListeners('pre.foo'));
    }

    public function testStopPropagationAppliesToTheListenersOfTheParent()
    {
        $dispatcher = $this->createEventDispatcher();
        $called = false;
        $this->parent->addListener('pre.foo', static function () use (&$called): void { $called = true; }, -10);
        $dispatcher->addListener('pre.foo', static function (Event $event): void { $event->stopPropagation(); });

        $dispatcher->dispatch(new Event(), 'pre.foo');

        $this->assertFalse($called);
    }
}
