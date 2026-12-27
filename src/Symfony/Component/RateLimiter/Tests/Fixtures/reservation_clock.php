<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\RateLimiter;

use PHPUnit\Framework\Assert;

function microtime(bool $asFloat): float
{
    return 1000.0;
}

function sleep(int $seconds): int
{
    Assert::assertSame(7200, $seconds);

    return 0;
}

function usleep(int $microseconds): void
{
    Assert::assertSame(500000, $microseconds);
}
