<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\ConstructorParameterType;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Shipment::class)]
class ShipmentRenamedInput
{
    #[Map(target: 'address')]
    public AddressInput $origin;

    public function __construct()
    {
        $this->origin = new AddressInput();
    }
}
