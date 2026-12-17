<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Tests\Command;

use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Command\StopWorkersCommand;

class StopWorkersCommandTest extends TestCase
{
    public function testItSetsCacheItem()
    {
        $cachePool = $this->createMock(CacheItemPoolInterface::class);
        $cacheItem = $this->createMock(CacheItemInterface::class);
        $cacheItem->expects($this->once())->method('set');
        $cachePool->expects($this->once())->method('getItem')->willReturn($cacheItem);
        $cachePool->expects($this->once())->method('save')->with($cacheItem)->willReturn(true);

        $command = new StopWorkersCommand($cachePool);

        $tester = new CommandTester($command);
        $tester->execute([]);
    }

    public function testItStopsTheWorkersOfTheGivenTransports()
    {
        $savedKeys = [];
        $cachePool = $this->createStub(CacheItemPoolInterface::class);
        $cachePool->method('getItem')->willReturnCallback(function (string $key) {
            $item = $this->createStub(CacheItemInterface::class);
            $item->method('getKey')->willReturn($key);

            return $item;
        });
        $cachePool->method('save')->willReturnCallback(static function (CacheItemInterface $item) use (&$savedKeys): bool {
            $savedKeys[] = $item->getKey();

            return true;
        });

        $tester = new CommandTester(new StopWorkersCommand($cachePool));
        $tester->execute(['receivers' => ['scheduler_default', 'async']]);

        $this->assertSame(['workers.restart_requested_timestamp.scheduler_default', 'workers.restart_requested_timestamp.async'], $savedKeys);
        $this->assertStringContainsString('Signal successfully sent to stop the workers that consume "scheduler_default", "async".', preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }

    public function testSuccessMessageGoesToStdout()
    {
        $cachePool = $this->createStub(CacheItemPoolInterface::class);
        $cacheItem = $this->createStub(CacheItemInterface::class);
        $cacheItem->method('set');
        $cachePool->method('getItem')->willReturn($cacheItem);
        $cachePool->method('save')->willReturn(true);

        $command = new StopWorkersCommand($cachePool);

        $tester = new CommandTester($command);
        $tester->execute([], ['capture_stderr_separately' => true]);

        $stdout = $tester->getDisplay();
        $stderr = $tester->getErrorOutput();

        $this->assertStringContainsString('Signal successfully sent', $stdout);
        $this->assertStringNotContainsString('Signal successfully sent', $stderr);
    }

    public function testItFailsWhenTheSignalCannotBeSaved()
    {
        $cachePool = $this->createStub(CacheItemPoolInterface::class);
        $cachePool->method('getItem')->willReturn($this->createStub(CacheItemInterface::class));
        $cachePool->method('save')->willReturn(false);

        $tester = new CommandTester(new StopWorkersCommand($cachePool));

        $this->assertSame(1, $tester->execute([], ['capture_stderr_separately' => true]));
        $this->assertStringContainsString('Failed to send the signal', $tester->getErrorOutput());
        $this->assertSame('', $tester->getDisplay());
    }
}
