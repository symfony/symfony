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

class ShipmentWithAddressTransform
{
    #[Map(source: 'address', transform: [self::class, 'toAddress'])]
    public Address $address;

    public function __construct(AddressInput $address)
    {
        $this->address = self::toAddress($address);
    }

    public static function toAddress(AddressInput $input): Address
    {
        $address = new Address();
        $address->city = strtoupper($input->city);

        return $address;
    }
}
