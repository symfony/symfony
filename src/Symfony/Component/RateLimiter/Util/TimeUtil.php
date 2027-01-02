<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RateLimiter\Util;

/**
 * @author Wouter de Jong <wouter@wouterj.nl>
 *
 * @internal
 */
final class TimeUtil
{
    public static function dateIntervalToSeconds(\DateInterval $interval): int
    {
        $now = \DateTimeImmutable::createFromTimestamp(time());

        return $now->add($interval)->getTimestamp() - $now->getTimestamp();
    }

    /**
     * Counts from the anchor, as adding the periods one by one would lose its time of day after a day where this time does not exist.
     */
    public static function addPeriodsOfDays(\DateTimeImmutable $anchor, \DateInterval $interval, int $periods): \DateTimeImmutable
    {
        return $anchor->modify(\sprintf('%+d days', $periods * $interval->d));
    }
}
