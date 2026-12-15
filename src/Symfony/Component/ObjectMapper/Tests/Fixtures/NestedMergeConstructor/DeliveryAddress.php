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
#[Map(target: RequiredCityDelivery::class)]
#[Map(target: ChildDelivery::class)]
#[Map(target: SetHookDelivery::class)]
#[Map(target: GetHookDelivery::class)]
class DeliveryAddress
{
    public string $city = 'Paris';
    public string $zip = '75001';
}
