<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\NestedMergeConstructor;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Schedule::class)]
class ScheduleDates
{
    public \DateTimeImmutable $startsAt;

    public function __construct()
    {
        $this->startsAt = new \DateTimeImmutable('2026-12-24');
    }
}
