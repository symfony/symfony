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

class Delivery
{
    public ?Address $address = null;

    public function __construct(?AddressSource $address = null)
    {
        $this->address = new Address();
        $this->address->city = $address?->city ?? '';
    }
}
