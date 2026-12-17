<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource;

use Symfony\Component\ObjectMapper\Attribute\Map;

class NonPromotedCustomer
{
    public ?Address $address = null;

    #[Map(source: 'name', transform: 'strtoupper')]
    public string $name = '';

    public function __construct(Address $address, string $name = '')
    {
        $this->address = $address;
        $this->name = $name;
    }
}
