<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\EnumMapping;

class ComputedStatusSource
{
    public function __construct(
        private bool $active = true,
    ) {
    }

    public function getStatus(): StringStatus
    {
        return $this->active ? StringStatus::Active : StringStatus::Inactive;
    }
}
