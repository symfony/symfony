<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Scheduler\Tests\OneTimeTask\Store;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\OneTimeTask\OneTimeTaskState;
use Symfony\Component\Scheduler\OneTimeTask\Store\OneTimeTaskStoreInterface;

abstract class OneTimeTaskStoreTestCase extends TestCase
{
    abstract protected function createStore(): OneTimeTaskStoreInterface;

    public function testATaskIsCreatedOnce()
    {
        $store = $this->createStore();
        $now = new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('Europe/Berlin'));

        $this->assertNull($store->get('2026-12-a'));
        $this->assertTrue($store->create('2026-12-a', OneTimeTaskState::Dispatched, $now));
        $this->assertFalse($store->create('2026-12-a', OneTimeTaskState::Skipped, $now->modify('+1 minute')));

        $record = $store->get('2026-12-a');

        $this->assertSame('2026-12-a', $record->id);
        $this->assertSame(OneTimeTaskState::Dispatched, $record->state);
        $this->assertSame($now->getTimestamp(), $record->createdAt->getTimestamp());
        $this->assertSame($now->getTimestamp(), $record->updatedAt->getTimestamp());
        $this->assertNull($record->error);
    }

    public function testATransitionMovesTheRecord()
    {
        $store = $this->createStore();
        $createdAt = new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('UTC'));
        $failedAt = $createdAt->modify('+5 minutes');
        $store->create('2026-12-a', OneTimeTaskState::Dispatched, $createdAt);

        $store->transition('2026-12-a', OneTimeTaskState::Failed, $failedAt, [], 'RuntimeException: The index is not reachable.');

        $record = $store->get('2026-12-a');

        $this->assertSame(OneTimeTaskState::Failed, $record->state);
        $this->assertSame('RuntimeException: The index is not reachable.', $record->error);
        $this->assertSame($createdAt->getTimestamp(), $record->createdAt->getTimestamp());
        $this->assertSame($failedAt->getTimestamp(), $record->updatedAt->getTimestamp());
    }

    public function testATransitionReplacesTheError()
    {
        $store = $this->createStore();
        $now = new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('UTC'));
        $store->create('2026-12-a', OneTimeTaskState::Dispatched, $now);
        $store->transition('2026-12-a', OneTimeTaskState::Failed, $now, [], 'RuntimeException: The index is not reachable.');

        $store->transition('2026-12-a', OneTimeTaskState::Done, $now);

        $record = $store->get('2026-12-a');

        $this->assertSame(OneTimeTaskState::Done, $record->state);
        $this->assertNull($record->error);
    }

    public function testATransitionOnlyMovesARecordInOneOfTheGivenStates()
    {
        $store = $this->createStore();
        $now = new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('UTC'));
        $store->create('2026-12-a', OneTimeTaskState::Done, $now);
        $store->create('2026-12-b', OneTimeTaskState::Dispatched, $now);

        $store->transition('2026-12-a', OneTimeTaskState::Failed, $now, [OneTimeTaskState::Dispatched, OneTimeTaskState::Failed], 'Too late.');
        $store->transition('2026-12-b', OneTimeTaskState::Failed, $now, [OneTimeTaskState::Dispatched, OneTimeTaskState::Failed], 'In time.');

        $this->assertSame(OneTimeTaskState::Done, $store->get('2026-12-a')->state);
        $this->assertNull($store->get('2026-12-a')->error);
        $this->assertSame(OneTimeTaskState::Failed, $store->get('2026-12-b')->state);
        $this->assertSame('In time.', $store->get('2026-12-b')->error);
    }

    public function testATransitionDoesNotCreateARecord()
    {
        $store = $this->createStore();

        $store->transition('2026-12-a', OneTimeTaskState::Done, new \DateTimeImmutable());

        $this->assertNull($store->get('2026-12-a'));
        $this->assertSame([], $store->all());
    }

    public function testForgettingARecordMakesItsTaskPendingAgain()
    {
        $store = $this->createStore();
        $now = new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('UTC'));
        $store->create('2026-12-a', OneTimeTaskState::Dispatched, $now);
        $store->create('2026-12-b', OneTimeTaskState::Dispatched, $now);

        $store->forget('2026-12-a');
        $store->forget('2026-12-z');

        $this->assertNull($store->get('2026-12-a'));
        $this->assertSame(['2026-12-b'], array_keys($store->all()));
        $this->assertTrue($store->create('2026-12-a', OneTimeTaskState::Dispatched, $now));
    }

    public function testForgettingOnlyRemovesARecordInOneOfTheGivenStates()
    {
        $store = $this->createStore();
        $now = new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('UTC'));
        $store->create('2026-12-a', OneTimeTaskState::Done, $now);
        $store->create('2026-12-b', OneTimeTaskState::Dispatched, $now);

        $store->forget('2026-12-a', [OneTimeTaskState::Dispatched]);
        $store->forget('2026-12-b', [OneTimeTaskState::Dispatched]);
        $store->forget('2026-12-z', [OneTimeTaskState::Dispatched]);

        $this->assertSame(OneTimeTaskState::Done, $store->get('2026-12-a')->state);
        $this->assertNull($store->get('2026-12-b'));
    }

    public function testAllRecordsAreOrderedById()
    {
        $store = $this->createStore();
        $now = new \DateTimeImmutable('2026-12-06 03:12:44', new \DateTimeZone('UTC'));
        $store->create('2026-12-b', OneTimeTaskState::Skipped, $now);
        $store->create('2026-11-z', OneTimeTaskState::Done, $now);
        $store->create('2026-12-a', OneTimeTaskState::Dispatched, $now);

        $records = $store->all();

        $this->assertSame(['2026-11-z', '2026-12-a', '2026-12-b'], array_keys($records));
        $this->assertSame(OneTimeTaskState::Done, $records['2026-11-z']->state);
        $this->assertSame(OneTimeTaskState::Dispatched, $records['2026-12-a']->state);
        $this->assertSame(OneTimeTaskState::Skipped, $records['2026-12-b']->state);
    }
}
