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

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: PreparedOrder::class, transform: [PreparedOrder::class, 'prepare'])]
class PreparedOrderInput
{
    public string $customer = 'Ana';
}
