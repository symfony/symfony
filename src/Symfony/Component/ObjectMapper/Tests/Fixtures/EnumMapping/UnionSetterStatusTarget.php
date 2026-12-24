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

class UnionSetterStatusTarget
{
    private StringStatus $status = StringStatus::Active;

    public function getStatus(): StringStatus
    {
        return $this->status;
    }

    public function setStatus(string|StringStatus $status): void
    {
        $this->status = \is_string($status) ? StringStatus::tryFrom($status) ?? StringStatus::Inactive : $status;
    }
}
