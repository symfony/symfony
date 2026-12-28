<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Clock\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\ClockAwareTrait;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Clock\MockClock;

class ClockAwareTraitTest extends TestCase
{
    #[TestWith(['1969-12-31 23:59:59.999999 UTC'])]
    #[TestWith(['2024-07-01 12:00:00.123456 Europe/Paris'])]
    #[TestWith(['2024-01-01 00:00:00 +05:45'])]
    public function testNowConvertsPsrClockResult(string $date)
    {
        $now = new \DateTimeImmutable($date);
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn($now);
        $sut = new ClockAwareTestImplem();
        $sut->setClock($clock);

        $result = $sut->now();

        $this->assertInstanceOf(DatePoint::class, $result);
        $this->assertSame($now->format('U.u e'), $result->format('U.u e'));
    }

    public function testTrait()
    {
        $sut = new ClockAwareTestImplem();

        $this->assertInstanceOf(DatePoint::class, $sut->now());

        $clock = new MockClock();
        $sut = new $sut();
        $sut->setClock($clock);

        $ts = $sut->now()->getTimestamp();
        $this->assertEquals($clock->now(), $sut->now());
        $clock->sleep(1);
        $this->assertEquals($clock->now(), $sut->now());
        $this->assertSame(1.0, round($sut->now()->getTimestamp() - $ts, 1));
    }
}

class ClockAwareTestImplem
{
    use ClockAwareTrait {
        now as public;
    }
}
