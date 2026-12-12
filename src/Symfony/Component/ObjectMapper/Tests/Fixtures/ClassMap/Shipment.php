<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\ClassMap;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(null, ShipmentInput::class)]
class Shipment
{
    #[Map(null, 'reference')]
    public string $number = '';

    public function __construct(
        public string $status = '',
    ) {
    }
}
