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

#[Map(source: PlainOrderInput::class, transform: [self::class, 'prepare'])]
class Order
{
    public function __construct(
        public string $customer = '',
        public int $quantity = 1,
        public readonly string $status = 'new',
        public $country = 'FR',
    ) {
    }

    public static function prepare(self $order): self
    {
        return $order;
    }
}
