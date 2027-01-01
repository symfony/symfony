<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\RuntimeException;
use Symfony\Component\Messenger\TransportPauser;

class TransportPauserTest extends TestCase
{
    public function testPauseAndResume()
    {
        $cachePool = new ArrayAdapter();
        $pauser = new TransportPauser($cachePool, ['async', 'app:emails', 'payments']);
        $workerPauser = new TransportPauser($cachePool, []);

        $this->assertFalse($workerPauser->isPaused('async'));

        $pauser->pause('async', 'app:emails');

        $this->assertTrue($workerPauser->isPaused('async'));
        $this->assertTrue($workerPauser->isPaused('app:emails'));
        $this->assertFalse($workerPauser->isPaused('payments'));

        $pauser->resume('async');

        $this->assertFalse($workerPauser->isPaused('async'));
        $this->assertTrue($workerPauser->isPaused('app:emails'));
    }

    public function testAllTheNamesOfATransportShareTheSamePause()
    {
        $pauser = new TransportPauser(new ArrayAdapter(), ['emails', 'payments'], ['messenger.transport.emails' => 'emails', 'messenger.transport.payments' => 'payments']);

        $pauser->pause('emails');

        $this->assertTrue($pauser->isPaused('emails'));
        $this->assertTrue($pauser->isPaused('messenger.transport.emails'));
        $this->assertFalse($pauser->isPaused('messenger.transport.payments'));

        $pauser->resume('messenger.transport.emails');

        $this->assertFalse($pauser->isPaused('emails'));

        $pauser->pause('messenger.transport.emails');

        $this->assertTrue($pauser->isPaused('emails'));
    }

    public function testResumingATransportThatIsNotPausedDoesNothing()
    {
        $pauser = new TransportPauser(new ArrayAdapter(), ['async']);
        $pauser->resume('async');

        $this->assertFalse($pauser->isPaused('async'));
    }

    public function testAResumedTransportIsNotPausedWhenHasItemIsOutdated()
    {
        // FilesystemAdapter::hasItem() relies on the stat cache of PHP, which can be outdated in a worker
        $item = $this->createStub(CacheItemInterface::class);
        $item->method('isHit')->willReturn(false);
        $cachePool = $this->createStub(CacheItemPoolInterface::class);
        $cachePool->method('hasItem')->willReturn(true);
        $cachePool->method('getItem')->willReturn($item);

        $this->assertFalse(new TransportPauser($cachePool, [])->isPaused('async'));
    }

    public function testNothingIsPausedWhenATransportDoesNotExist()
    {
        $pauser = new TransportPauser(new ArrayAdapter(), ['async', 'emails']);

        try {
            $pauser->pause('async', 'emial');
            $this->fail('An unknown transport must throw.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('The transport "emial" does not exist or is synchronous. Valid transports are: "async", "emails".', $e->getMessage());
            $this->assertFalse($pauser->isPaused('async'));
        }
    }

    public function testResumeFailsWhenATransportDoesNotExist()
    {
        $pauser = new TransportPauser(new ArrayAdapter(), ['async']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The transport "emial" does not exist or is synchronous.');

        $pauser->resume('emial');
    }

    public function testPauseFailsWhenTheSignalCannotBeSaved()
    {
        $item = $this->createStub(CacheItemInterface::class);
        $item->method('set')->willReturnSelf();
        $cachePool = $this->createMock(CacheItemPoolInterface::class);
        $cachePool->method('getItem')->willReturn($item);
        // the other transports are still paused
        $cachePool->expects($this->exactly(2))->method('save')->willReturn(false, true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to send the signal to pause the transports.');

        new TransportPauser($cachePool, ['async', 'emails'])->pause('async', 'emails');
    }

    public function testResumeFailsWhenTheSignalCannotBeRemoved()
    {
        $cachePool = $this->createStub(CacheItemPoolInterface::class);
        $cachePool->method('deleteItems')->willReturn(false);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Failed to send the signal to resume the transports.');

        new TransportPauser($cachePool, ['async'])->resume('async');
    }
}
