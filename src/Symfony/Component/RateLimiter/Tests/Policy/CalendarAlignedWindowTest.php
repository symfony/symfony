<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RateLimiter\Tests\Policy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\Policy\CalendarAlignedWindow;

class CalendarAlignedWindowTestToStringGadget
{
    public static bool $fired = false;

    public function __toString(): string
    {
        self::$fired = true;

        return 'now';
    }
}

class CalendarAlignedWindowTest extends TestCase
{
    #[DataProvider('provideTrampolineSlots')]
    public function testUnserializeRejectsObjectInStringSlot(string $slot)
    {
        $data = [
            'i' => 'id',
            'm' => 10,
            'h' => 0,
            's' => '2026-01-01T00:00:00.000000+00:00',
            'e' => '2026-02-01T00:00:00.000000+00:00',
            'd' => null,
            'a' => '2026-01-01T00:00:00.000000+00:00',
        ];
        $data[$slot] = new CalendarAlignedWindowTestToStringGadget();
        $payload = \sprintf('O:%d:"%s":%d:{', \strlen(CalendarAlignedWindow::class), CalendarAlignedWindow::class, \count($data));
        foreach ($data as $key => $value) {
            $payload .= serialize($key).serialize($value);
        }
        $payload .= '}';
        CalendarAlignedWindowTestToStringGadget::$fired = false;

        try {
            unserialize($payload);
            $this->fail('Expected BadMethodCallException.');
        } catch (\BadMethodCallException $e) {
        }

        $this->assertFalse(CalendarAlignedWindowTestToStringGadget::$fired, '__toString gadget must not fire during unserialize');
    }

    public static function provideTrampolineSlots(): iterable
    {
        yield 'id' => ['i'];
        yield 'periodStart' => ['s'];
        yield 'periodEnd' => ['e'];
        yield 'anchor' => ['a'];
    }
}
