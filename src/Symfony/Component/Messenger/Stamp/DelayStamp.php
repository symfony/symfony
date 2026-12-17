<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Stamp;

use Symfony\Component\Clock\Clock;

/**
 * Apply this stamp to delay delivery of your message on a transport.
 */
final class DelayStamp implements StampInterface
{
    /**
     * @param int $delay The delay in milliseconds
     */
    public function __construct(
        private readonly int $delay,
    ) {
    }

    public function getDelay(): int
    {
        return $this->delay;
    }

    public static function delayFor(\DateInterval $interval): self
    {
        $now = Clock::get()->withTimeZone(new \DateTimeZone('UTC'))->now();

        return new self(self::getMilliseconds($now, $now->add($interval)));
    }

    public static function delayUntil(\DateTimeInterface $dateTime): self
    {
        return new self(self::getMilliseconds(Clock::get()->now(), $dateTime));
    }

    private static function getMilliseconds(\DateTimeInterface $from, \DateTimeInterface $to): int
    {
        return (int) round(($to->getTimestamp() - $from->getTimestamp()) * 1000 + ((int) $to->format('u') - (int) $from->format('u')) / 1000);
    }
}
