<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\NewInInitializer;

class Order
{
    public function __construct(
        public string $name,
        public OrderOptions $options = new OrderOptions(),
        public array $history = ['options' => new OrderOptions()],
        public OrderStatus $status = OrderStatus::Pending,
    ) {
    }
}
