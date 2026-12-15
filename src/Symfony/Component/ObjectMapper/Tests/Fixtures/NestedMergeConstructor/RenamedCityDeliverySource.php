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

#[Map(target: Delivery::class)]
class RenamedCityDeliverySource
{
    #[Map(target: 'city')]
    public string $town = 'Lyon';

    public DeliveryAddress $address;

    public function __construct()
    {
        $this->address = new DeliveryAddress();
    }
}
