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

#[Map(target: Customer::class)]
class Shopper
{
    public function getAddress(): AddressSource
    {
        return new AddressSource();
    }

    public function getName(): string
    {
        return 'ana';
    }
}
