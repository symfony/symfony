<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\PassThroughTransform;

class Event
{
    public \DateTimeImmutable $startsAt;

    public function __construct(string $startsAt = '2026-01-01')
    {
        $this->startsAt = new \DateTimeImmutable($startsAt);
    }

    public static function prepare(self $event): self
    {
        return $event;
    }
}
