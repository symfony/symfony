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

class ScalarSetterStatusTarget
{
    private StringStatus $status = StringStatus::Inactive;

    public function getStatus(): StringStatus
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = StringStatus::from($status);
    }
}
