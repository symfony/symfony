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

class PreparedOrder
{
    public function __construct(
        public string $customer = '',
        public int $quantity = 1,
    ) {
    }

    public static function prepare(self $order): self
    {
        $order->quantity = 5;

        return $order;
    }
}
