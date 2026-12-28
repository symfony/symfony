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
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\EventDispatcher\Event;

class EventDispatcherTest extends TestCase
{
    /* Some pseudo events */
    private const preFoo = 'pre.foo';
    private const postFoo = 'post.foo';
    private const preBar = 'pre.bar';

    private EventDispatcher $dispatcher;
    private TestEventListener $listener;

    protected function setUp(): void
    {
        $this->dispatcher = $this->createEventDispatcher();
        $this->listener = new TestEventListener();
    }

    protected function createEventDispatcher()
    {
        return new EventDispatcher();
    }

    public function testInitialState()
    {
        $this->assertEquals([], $this->dispatcher->getListeners());
        $this->assertFalse($this->dispatcher->hasListeners(self::preFoo));
        $this->assertFalse($this->dispatcher->hasListeners(self::postFoo));
    }

    public function testAddListener()
    {
        $this->dispatcher->addListener('pre.foo', [$this->listener, 'preFoo']);
        $this->dispatcher->addListener('post.foo', $this->listener->postFoo(...));
        $this->assertTrue($this->dispatcher->hasListeners());
        $this->assertTrue($this->dispatcher->hasListeners(self::preFoo));
        $this->assertTrue($this->dispatcher->hasListeners(self::postFoo));
        $this->assertCount(1, $this->dispatcher->getListeners(self::preFoo));
        $this->assertCount(1, $this->dispatcher->getListeners(self::postFoo));
        $this->assertCount(2, $this->dispatcher->getListeners());
    }

    public function testGetListenersSortsByPriority()
    {
        $listener1 = new TestEventListener();
        $listener2 = new TestEventListener();
        $listener3 = new TestEventListener();
        $listener4 = new TestEventListener();
        $listener1->name = '1';
        $listener2->name = '2';
        $listener3->name = '3';
        $listener4->name = '4';

        $this->dispatcher->addListener('pre.foo', [$listener1, 'preFoo'], -10);
        $this->dispatcher->addListener('pre.foo', [$listener2, 'preFoo'], 10);
        $this->dispatcher->addListener('pre.foo', [$listener3, 'preFoo']);
        $this->dispatcher->addListener('pre.foo', $listener4Listener = $listener4->preFoo(...), 20);

        $expected = [
            $listener4Listener,
            [$listener2, 'preFoo'],
            [$listener3, 'preFoo'],
            [$listener1, 'preFoo'],
        ];

        $this->assertSame($expected, $this->dispatcher->getListeners('pre.foo'));
    }

    public function testGetAllListenersSortsByPriority()
    {
        $listener1 = new TestEventListener();
        $listener2 = new TestEventListener();
        $listener3 = new TestEventListener();
        $listener4 = new TestEventListener();
        $listener5 = new TestEventListener();
        $listener6 = new TestEventListener();

        $this->dispatcher->addListener('pre.foo', $listener1, -10);
        $this->dispatcher->addListener('pre.foo', $listener2);
        $this->dispatcher->addListener('pre.foo', $listener3, 10);
        $this->dispatcher->addListener('post.foo', $listener4, -10);
        $this->dispatcher->addListener('post.foo', $listener5);
        $this->dispatcher->addListener('post.foo', $listener6, 10);

        $expected = [
            'pre.foo' => [$listener3, $listener2, $listener1],
            'post.foo' => [$listener6, $listener5, $listener4],
        ];

        $this->assertSame($expected, $this->dispatcher->getListeners());
    }

    public function testGetListenerPriority()
    {
        $listener1 = new TestEventListener();
        $listener2 = new TestEventListener();

        $this->dispatcher->addListener('pre.foo', $listener1, -10);
        $this->dispatcher->addListener('pre.foo', $listener2);

        $this->assertSame(-10, $this->dispatcher->getListenerPriority('pre.foo', $listener1));
        $this->assertSame(0, $this->dispatcher->getListenerPriority('pre.foo', $listener2));
        $this->assertNull($this->dispatcher->getListenerPriority('pre.bar', $listener2));
        $this->assertNull($this->dispatcher->getListenerPriority('pre.foo', static function () {}));
    }

    public function testDispatch()
    {
        $this->dispatcher->addListener('pre.foo', [$this->listener, 'preFoo']);
        $this->dispatcher->addListener('post.foo', $this->listener->postFoo(...));
        $this->dispatcher->dispatch(new Event(), self::preFoo);
        $this->assertTrue($this->listener->preFooInvoked);
        $this->assertFalse($this->listener->postFooInvoked);
        $this->assertInstanceOf(Event::class, $this->dispatcher->dispatch(new Event(), 'noevent'));
        $this->assertInstanceOf(Event::class, $this->dispatcher->dispatch(new Event(), self::preFoo));
        $event = new Event();
        $return = $this->dispatcher->dispatch($event, self::preFoo);
        $this->assertSame($event, $return);
    }

    public function testDispatchCallsOverriddenCallListenersWithOneListener()
    {
        $dispatcher = new class extends EventDispatcher {
            public int $calls = 0;

            protected function callListeners(iterable $listeners, string $eventName, object $event): void
            {
                ++$this->calls;
                parent::callListeners($listeners, $eventName, $event);
            }
        };
        $listenerCalls = 0;
        $dispatcher->addListener('test', static function () use (&$listenerCalls): void {
            ++$listenerCalls;
        });

        $event = new \stdClass();
        $dispatcher->dispatch($event, 'test');
        $dispatcher->dispatch($event, 'test');

        $this->assertSame(2, $listenerCalls);
        $this->assertSame(2, $dispatcher->calls);
    }

    public function testDispatchForClosure()
    {
        $invoked = 0;
        $listener = static function () use (&$invoked) {
            ++$invoked;
        };
        $this->dispatcher->addListener('pre.foo', $listener);
        $this->dispatcher->addListener('post.foo', $listener);
        $this->dispatcher->dispatch(new Event(), self::preFoo);
        $this->assertEquals(1, $invoked);
    }

    public function testStopEventPropagation()
    {
        $otherListener = new TestEventListener();

        // postFoo() stops the propagation, so only one listener should
        // be executed
        // Manually set priority to enforce $this->listener to be called first
        $this->dispatcher->addListener('post.foo', [$this->listener, 'postFoo'], 10);
        $this->dispatcher->addListener('post.foo', $otherListener->postFoo(...));
        $this->dispatcher->dispatch(new Event(), self::postFoo);
        $this->assertTrue($this->listener->postFooInvoked);
        $this->assertFalse($otherListener->postFooInvoked);
    }

    public function testDispatchSkipsSingleListenerWhenPropagationIsAlreadyStopped()
    {
        $this->dispatcher->addListener('post.foo', [$this->listener, 'postFoo']);
        $event = new Event();
        $event->stopPropagation();

        $this->dispatcher->dispatch($event, self::postFoo);
        $this->dispatcher->dispatch($event, self::postFoo);

        $this->assertFalse($this->listener->postFooInvoked);
    }

    public function testDispatchByPriority()
    {
        $invoked = [];
        $listener1 = static function () use (&$invoked) {
            $invoked[] = '1';
        };
        $listener2 = static function () use (&$invoked) {
            $invoked[] = '2';
        };
        $listener3 = static function () use (&$invoked) {
            $invoked[] = '3';
        };
        $this->dispatcher->addListener('pre.foo', $listener1, -10);
        $this->dispatcher->addListener('pre.foo', $listener2);
        $this->dispatcher->addListener('pre.foo', $listener3, 10);
        $this->dispatcher->dispatch(new Event(), self::preFoo);
        $this->assertEquals(['3', '2', '1'], $invoked);
    }

    public function testListenerAddedDuringDispatchRunsOnNextDispatch()
    {
        $calls = 0;
        $listener = static function () use (&$calls) {
            ++$calls;
        };
        $this->dispatcher->addListener('foo', function () use ($listener) {
            $this->dispatcher->addListener('foo', $listener);
        });

        $this->dispatcher->dispatch(new Event(), 'foo');
        $this->assertSame(0, $calls);

        $this->dispatcher->dispatch(new Event(), 'foo');
        $this->assertSame(1, $calls);
    }

    public function testRemovingAPendingListenerTakesEffectOnNextDispatch()
    {
        $calls = 0;
        $listener = static function () use (&$calls) {
            ++$calls;
        };
        $this->dispatcher->addListener('foo', $listener);
        $this->dispatcher->addListener('foo', function () use ($listener) {
            $this->dispatcher->removeListener('foo', $listener);
        }, 10);

        $this->dispatcher->dispatch(new Event(), 'foo');
        $this->assertSame(1, $calls);

        $this->dispatcher->dispatch(new Event(), 'foo');
        $this->assertSame(1, $calls);
    }

    public function testListenerCanRemoveItselfDuringDispatch()
    {
        $calls = 0;
        $listener = function () use (&$listener, &$calls) {
            ++$calls;
            $this->dispatcher->removeListener('foo', $listener);
        };
        $this->dispatcher->addListener('foo', $listener);

        $this->dispatcher->dispatch(new Event(), 'foo');
        $this->dispatcher->dispatch(new Event(), 'foo');

        $this->assertSame(1, $calls);
    }

    public function testRemoveListener()
    {
        $this->dispatcher->addListener('pre.bar', $this->listener);
        $this->assertTrue($this->dispatcher->hasListeners(self::preBar));
        $this->dispatcher->removeListener('pre.bar', $this->listener);
        $this->assertFalse($this->dispatcher->hasListeners(self::preBar));
        $this->dispatcher->removeListener('notExists', $this->listener);
    }

    public function testAddSubscriber()
    {
        $eventSubscriber = new TestEventSubscriber();
        $this->dispatcher->addSubscriber($eventSubscriber);
        $this->assertTrue($this->dispatcher->hasListeners(self::preFoo));
        $this->assertTrue($this->dispatcher->hasListeners(self::postFoo));
    }

    public function testAddSubscriberWithNamedKeys()
    {
        $eventSubscriber = new TestEventSubscriberWithNamedKeys();
        $this->dispatcher->addSubscriber($eventSubscriber);

        $this->assertTrue($this->dispatcher->hasListeners('pre.foo'));
        $this->assertTrue($this->dispatcher->hasListeners('post.foo'));
        $this->assertSame(10, $this->dispatcher->getListenerPriority('pre.foo', [$eventSubscriber, 'preFoo']));
        $this->assertSame(0, $this->dispatcher->getListenerPriority('post.foo', [$eventSubscriber, 'postFoo']));
    }

    public function testAddSubscriberWithNamedKeysAndMultipleListeners()
    {
        $this->dispatcher->addSubscriber(new TestEventSubscriberWithNamedKeysAndMultipleListeners());

        $listeners = $this->dispatcher->getListeners('pre.foo');
        $this->assertCount(3, $listeners);
        $this->assertSame('preFoo3', $listeners[0][1]);
        $this->assertSame('preFoo2', $listeners[1][1]);
        $this->assertSame('preFoo1', $listeners[2][1]);
    }

    public function testRemoveSubscriberWithNamedKeys()
    {
        $eventSubscriber = new TestEventSubscriberWithNamedKeys();
        $this->dispatcher->addSubscriber($eventSubscriber);
        $this->assertTrue($this->dispatcher->hasListeners('pre.foo'));

        $this->dispatcher->removeSubscriber($eventSubscriber);
        $this->assertFalse($this->dispatcher->hasListeners('pre.foo'));
        $this->assertFalse($this->dispatcher->hasListeners('post.foo'));
    }

    public function testRemoveSubscriberWithNamedKeysAndMultipleListeners()
    {
        $eventSubscriber = new TestEventSubscriberWithNamedKeysAndMultipleListeners();
        $this->dispatcher->addSubscriber($eventSubscriber);
        $this->assertCount(3, $this->dispatcher->getListeners('pre.foo'));

        $this->dispatcher->removeSubscriber($eventSubscriber);
        $this->assertFalse($this->dispatcher->hasListeners('pre.foo'));
    }

    public function testAddSubscriberIgnoresOrderingConstraintsNextToAPriority()
    {
        $eventSubscriber = new TestEventSubscriberWithOrderingConstraints();
        $this->dispatcher->addSubscriber($eventSubscriber);

        $this->assertSame(10, $this->dispatcher->getListenerPriority('pre.foo', [$eventSubscriber, 'preFoo']));
        $this->assertSame(0, $this->dispatcher->getListenerPriority('post.foo', [$eventSubscriber, 'postFoo']));
        $this->assertSame(0, $this->dispatcher->getListenerPriority('post.foo', [$eventSubscriber, 'postFooToo']));

        $this->dispatcher->removeSubscriber($eventSubscriber);
        $this->assertFalse($this->dispatcher->hasListeners('pre.foo'));
        $this->assertFalse($this->dispatcher->hasListeners('post.foo'));
    }

    public function testAddSubscriberRejectsOrderingConstraintsWithoutPriority()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(\sprintf('The "before"/"after" keys of "%s::getSubscribedEvents()" for event "pre.foo" need a "priority" when the subscriber is added with "addSubscriber()": they only apply to subscribers registered as services.', TestEventSubscriberWithUnprioritizedOrderingConstraint::class));

        $this->dispatcher->addSubscriber(new TestEventSubscriberWithUnprioritizedOrderingConstraint());
    }

    public function testAddSubscriberRejectsOrderingConstraintsWithoutPriorityInAList()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('for event "post.foo" need a "priority"');

        $this->dispatcher->addSubscriber(new TestEventSubscriberWithUnprioritizedOrderingConstraintInAList());
    }

    public function testAddSubscriberWithPriorities()
    {
        $eventSubscriber = new TestEventSubscriber();
        $this->dispatcher->addSubscriber($eventSubscriber);

        $eventSubscriber = new TestEventSubscriberWithPriorities();
        $this->dispatcher->addSubscriber($eventSubscriber);

        $listeners = $this->dispatcher->getListeners('pre.foo');
        $this->assertTrue($this->dispatcher->hasListeners(self::preFoo));
        $this->assertCount(2, $listeners);
        $this->assertInstanceOf(TestEventSubscriberWithPriorities::class, $listeners[0][0]);
    }

    public function testAddSubscriberWithMultipleListeners()
    {
        $eventSubscriber = new TestEventSubscriberWithMultipleListeners();
        $this->dispatcher->addSubscriber($eventSubscriber);

        $listeners = $this->dispatcher->getListeners('pre.foo');
        $this->assertTrue($this->dispatcher->hasListeners(self::preFoo));
        $this->assertCount(2, $listeners);
        $this->assertEquals('preFoo2', $listeners[0][1]);
    }

    public function testRemoveSubscriber()
    {
        $eventSubscriber = new TestEventSubscriber();
        $this->dispatcher->addSubscriber($eventSubscriber);
        $this->assertTrue($this->dispatcher->hasListeners(self::preFoo));
        $this->assertTrue($this->dispatcher->hasListeners(self::postFoo));
        $this->dispatcher->removeSubscriber($eventSubscriber);
        $this->assertFalse($this->dispatcher->hasListeners(self::preFoo));
        $this->assertFalse($this->dispatcher->hasListeners(self::postFoo));
    }

    public function testRemoveSubscriberWithPriorities()
    {
        $eventSubscriber = new TestEventSubscriberWithPriorities();
        $this->dispatcher->addSubscriber($eventSubscriber);
        $this->assertTrue($this->dispatcher->hasListeners(self::preFoo));
        $this->dispatcher->removeSubscriber($eventSubscriber);
        $this->assertFalse($this->dispatcher->hasListeners(self::preFoo));
    }

    public function testRemoveSubscriberWithMultipleListeners()
    {
        $eventSubscriber = new TestEventSubscriberWithMultipleListeners();
        $this->dispatcher->addSubscriber($eventSubscriber);
        $this->assertTrue($this->dispatcher->hasListeners(self::preFoo));
        $this->assertCount(2, $this->dispatcher->getListeners(self::preFoo));
        $this->dispatcher->removeSubscriber($eventSubscriber);
        $this->assertFalse($this->dispatcher->hasListeners(self::preFoo));
    }

    public function testEventReceivesTheDispatcherInstanceAsArgument()
    {
        $listener = new TestWithDispatcher();
        $this->dispatcher->addListener('test', [$listener, 'foo']);
        $this->assertNull($listener->name);
        $this->assertNull($listener->dispatcher);
        $this->dispatcher->dispatch(new Event(), 'test');
        $this->assertEquals('test', $listener->name);
        $this->assertSame($this->dispatcher, $listener->dispatcher);
    }

    /**
     * @see https://bugs.php.net/62976
     *
     * This bug affects:
     *  - The PHP 5.3 branch for versions < 5.3.18
     *  - The PHP 5.4 branch for versions < 5.4.8
     *  - The PHP 5.5 branch is not affected
     */
    public function testWorkaroundForPhpBug62976()
    {
        $dispatcher = $this->createEventDispatcher();
        $dispatcher->addListener('bug.62976', new CallableClass());
        $dispatcher->removeListener('bug.62976', static function () {});
        $this->assertTrue($dispatcher->hasListeners('bug.62976'));
    }

    public function testHasListenersWhenAddedCallbackListenerIsRemoved()
    {
        $listener = static function () {};
        $this->dispatcher->addListener('foo', $listener);
        $this->dispatcher->removeListener('foo', $listener);
        $this->assertFalse($this->dispatcher->hasListeners());
    }

    public function testGetListenersWhenAddedCallbackListenerIsRemoved()
    {
        $listener = static function () {};
        $this->dispatcher->addListener('foo', $listener);
        $this->dispatcher->removeListener('foo', $listener);
        $this->assertSame([], $this->dispatcher->getListeners());
    }

    public function testHasListenersWithoutEventsReturnsFalseAfterHasListenersWithEventHasBeenCalled()
    {
        $this->assertFalse($this->dispatcher->hasListeners('foo'));
        $this->assertFalse($this->dispatcher->hasListeners());
    }

    public function testHasListenersIsLazy()
    {
        $called = 0;
        $listener = [static function () use (&$called) { ++$called; }, 'onFoo'];
        $this->dispatcher->addListener('foo', $listener);
        $this->assertTrue($this->dispatcher->hasListeners());
        $this->assertTrue($this->dispatcher->hasListeners('foo'));
        $this->assertSame(0, $called);
    }

    public function testDispatchLazyListener()
    {
        $dispatcher = new TestWithDispatcher();
        $called = 0;
        $factory = static function () use (&$called, $dispatcher) {
            ++$called;

            return $dispatcher;
        };
        $this->dispatcher->addListener('foo', [$factory, 'foo']);
        $this->assertSame(0, $called);
        $this->dispatcher->dispatch(new Event(), 'foo');
        $this->assertFalse($dispatcher->invoked);
        $this->dispatcher->dispatch(new Event(), 'foo');
        $this->assertSame(1, $called);

        $this->dispatcher->addListener('bar', [$factory]);
        $this->assertSame(1, $called);
        $this->dispatcher->dispatch(new Event(), 'bar');
        $this->assertTrue($dispatcher->invoked);
        $this->dispatcher->dispatch(new Event(), 'bar');
        $this->assertSame(2, $called);
    }

    public function testRemoveFindsLazyListeners()
    {
        $test = new TestWithDispatcher();
        $factory = static fn () => $test;

        $this->dispatcher->addListener('foo', [$factory, 'foo']);
        $this->assertTrue($this->dispatcher->hasListeners('foo'));
        $this->dispatcher->removeListener('foo', [$test, 'foo']);
        $this->assertFalse($this->dispatcher->hasListeners('foo'));

        $this->dispatcher->addListener('foo', [$test, 'foo']);
        $this->assertTrue($this->dispatcher->hasListeners('foo'));
        $this->dispatcher->removeListener('foo', [$factory, 'foo']);
        $this->assertFalse($this->dispatcher->hasListeners('foo'));
    }

    public function testRemoveKeepsLazyListenersLazy()
    {
        $called = 0;
        $factory = static function () use (&$called) {
            ++$called;

            return new TestWithDispatcher();
        };

        $this->dispatcher->addListener('foo', [$factory, 'foo']);
        $this->dispatcher->addListener('foo', $listener = static function () {});

        $this->dispatcher->removeListener('foo', $listener);

        $this->assertSame(0, $called);
        $this->assertTrue($this->dispatcher->hasListeners('foo'));
    }

    public function testRemoveByObjectKeepsLazyListenersLazy()
    {
        $called = 0;
        $test = new TestWithDispatcher();
        $factory = static function () use (&$called, $test) {
            ++$called;

            return $test;
        };

        $this->dispatcher->addListener('foo', [$factory, 'foo']);
        $this->dispatcher->addListener('foo', [static function () use (&$called) {
            ++$called;

            return new TestWithDispatcher();
        }, 'foo']);

        $this->dispatcher->removeListener('foo', [$test, 'foo']);
        $this->assertSame(0, $called);

        $this->assertCount(1, $this->dispatcher->getListeners('foo'));
    }

    public function testDispatchSkipsLazyListenerRemovedByObject()
    {
        $test = new TestWithDispatcher();
        $factory = static fn () => $test;

        $this->dispatcher->addListener('foo', [$factory, 'foo']);
        $this->dispatcher->removeListener('foo', [$test, 'foo']);
        $this->dispatcher->dispatch(new Event(), 'foo');

        $this->assertNull($test->name);
        $this->assertFalse($this->dispatcher->hasListeners('foo'));
    }

    public function testPriorityKeepsPendingRemovals()
    {
        $test = new TestWithDispatcher();
        $factory = static fn () => $test;
        $other = static function () {};

        $this->dispatcher->addListener('foo', [$factory, 'foo'], 3);
        $this->dispatcher->addListener('foo', $other, 5);
        $this->dispatcher->removeListener('foo', [$test, 'foo']);

        $this->assertSame(5, $this->dispatcher->getListenerPriority('foo', $other));
        $this->assertSame([$other], $this->dispatcher->getListeners('foo'));
    }

    public function testRemoveSubscriberKeepsLazyListenersLazy()
    {
        $called = 0;
        $subscriber = new TestEventSubscriber();
        $factory = static function () use (&$called, $subscriber) {
            ++$called;

            return $subscriber;
        };

        $this->dispatcher->addListener('pre.foo', [$factory, 'preFoo']);
        $this->dispatcher->removeSubscriber($subscriber);
        $this->assertSame(0, $called);

        $this->assertFalse($this->dispatcher->hasListeners('pre.foo'));
    }

    public function testPriorityKeepsLazyListenersLazy()
    {
        $called = 0;
        $factory = static function () use (&$called) {
            ++$called;

            return new TestWithDispatcher();
        };

        $this->dispatcher->addListener('foo', [$factory, 'foo'], 3);
        $this->dispatcher->addListener('foo', $listener = static function () {}, 5);

        $this->assertSame(5, $this->dispatcher->getListenerPriority('foo', $listener));
        $this->assertSame(0, $called);
    }

    public function testPriorityFindsLazyListeners()
    {
        $test = new TestWithDispatcher();
        $factory = static fn () => $test;

        $this->dispatcher->addListener('foo', [$factory, 'foo'], 3);
        $this->assertSame(3, $this->dispatcher->getListenerPriority('foo', [$test, 'foo']));
        $this->dispatcher->removeListener('foo', [$factory, 'foo']);

        $this->dispatcher->addListener('foo', [$test, 'foo'], 5);
        $this->assertSame(5, $this->dispatcher->getListenerPriority('foo', [$factory, 'foo']));
    }

    public function testGetLazyListeners()
    {
        $test = new TestWithDispatcher();
        $factory = static fn () => $test;

        $this->dispatcher->addListener('foo', [$factory, 'foo'], 3);
        $this->assertSame([[$test, 'foo']], $this->dispatcher->getListeners('foo'));

        $this->dispatcher->removeListener('foo', [$test, 'foo']);
        $this->dispatcher->addListener('bar', [$factory, 'foo'], 3);
        $this->assertSame(['bar' => [[$test, 'foo']]], $this->dispatcher->getListeners());
    }

    public function testGetListenersWhenLazyListenerAddsListeners()
    {
        $test1 = new TestWithDispatcher();
        $test2 = new TestWithDispatcher();
        $test3 = new TestWithDispatcher();
        $test4 = new TestWithDispatcher();
        $test1->name = '1';
        $test2->name = '2';
        $test3->name = '3';
        $test4->name = '4';
        $dispatcher = $this->dispatcher;
        $factory = static function () use ($dispatcher, $test2, $test3, $test4) {
            $dispatcher->addListener('foo', [$test3, 'foo'], 5);
            $dispatcher->addListener('foo', [$test4, 'foo']);

            return $test2;
        };

        $this->dispatcher->addListener('foo', [$test1, 'foo']);
        $this->dispatcher->addListener('foo', [$factory, 'foo']);

        $expected = [
            [$test3, 'foo'],
            [$test1, 'foo'],
            [$test2, 'foo'],
            [$test4, 'foo'],
        ];

        $this->assertSame($expected, $this->dispatcher->getListeners('foo'));
        $this->assertSame($expected, $this->dispatcher->getListeners('foo'));
    }

    public function testMutatingWhilePropagationIsStopped()
    {
        $testLoaded = false;
        $test = new TestEventListener();
        $this->dispatcher->addListener('foo', $test->postFoo(...));
        $this->dispatcher->addListener('foo', [static function () use ($test, &$testLoaded) {
            $testLoaded = true;

            return $test;
        }, 'preFoo']);

        $this->dispatcher->dispatch(new Event(), 'foo');

        $this->assertTrue($test->postFooInvoked);
        $this->assertFalse($test->preFooInvoked);

        $this->assertEquals(0, $this->dispatcher->getListenerPriority('foo', $test->postFoo(...)));

        $test->preFoo(new Event());
        $this->dispatcher->dispatch(new Event(), 'foo');

        $this->assertTrue($testLoaded);
    }

    public function testNamedClosures()
    {
        $listener = new TestEventListener();

        $callback1 = $listener(...);
        $callback2 = $listener(...);
        $callback3 = (new TestEventListener())(...);

        $this->assertNotSame($callback1, $callback2);
        $this->assertNotSame($callback1, $callback3);
        $this->assertNotSame($callback2, $callback3);

        $this->dispatcher->addListener('foo', $callback1, 3);
        $this->dispatcher->addListener('foo', $callback2, 2);
        $this->dispatcher->addListener('foo', $callback3, 1);

        $this->assertSame(3, $this->dispatcher->getListenerPriority('foo', $callback1));
        $this->assertSame(3, $this->dispatcher->getListenerPriority('foo', $callback2));

        $this->dispatcher->removeListener('foo', $callback1);

        $this->assertSame(['foo' => [$callback3]], $this->dispatcher->getListeners());
    }
}

class CallableClass
{
    public function __invoke()
    {
    }
}

class TestEventListener
{
    public string $name;
    public bool $preFooInvoked = false;
    public bool $postFooInvoked = false;

    /* Listener methods */

    public function preFoo($e)
    {
        $this->preFooInvoked = true;
    }

    public function postFoo($e)
    {
        $this->postFooInvoked = true;

        if (!$this->preFooInvoked) {
            $e->stopPropagation();
        }
    }

    public function __invoke()
    {
    }
}

class TestWithDispatcher
{
    public ?string $name = null;
    public ?EventDispatcher $dispatcher = null;
    public bool $invoked = false;

    public function foo($e, $name, $dispatcher)
    {
        $this->name = $name;
        $this->dispatcher = $dispatcher;
    }

    public function __invoke($e, $name, $dispatcher)
    {
        $this->name = $name;
        $this->dispatcher = $dispatcher;
        $this->invoked = true;
    }
}

class TestEventSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['pre.foo' => 'preFoo', 'post.foo' => 'postFoo'];
    }
}

class TestEventSubscriberWithPriorities implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            'pre.foo' => ['preFoo', 10],
            'post.foo' => ['postFoo'],
        ];
    }
}

class TestEventSubscriberWithMultipleListeners implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['pre.foo' => [
            ['preFoo1'],
            ['preFoo2', 10],
        ]];
    }
}

class TestEventSubscriberWithNamedKeys implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            'pre.foo' => ['method' => 'preFoo', 'priority' => 10],
            'post.foo' => ['method' => 'postFoo'],
        ];
    }
}

class TestEventSubscriberWithNamedKeysAndMultipleListeners implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['pre.foo' => [
            ['method' => 'preFoo1'],
            ['method' => 'preFoo2', 'priority' => 10],
            ['preFoo3', 20],
        ]];
    }
}

class TestEventSubscriberWithOrderingConstraints implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            'pre.foo' => ['method' => 'preFoo', 'priority' => 10, 'before' => 'some.listener'],
            'post.foo' => [
                ['method' => 'postFoo', 'priority' => 0, 'after' => ['some.listener', 'other.listener']],
                ['method' => 'postFooToo', 'before' => []],
            ],
        ];
    }
}

class TestEventSubscriberWithUnprioritizedOrderingConstraint implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['pre.foo' => ['method' => 'preFoo', 'before' => 'some.listener']];
    }
}

class TestEventSubscriberWithUnprioritizedOrderingConstraintInAList implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['post.foo' => [['postFoo', 5], ['method' => 'postFooToo', 'after' => 'some.listener']]];
    }
}
