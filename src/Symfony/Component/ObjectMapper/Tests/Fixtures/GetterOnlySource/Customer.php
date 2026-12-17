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

class Customer
{
    public function __construct(
        public ?Address $address = null,
        #[Map(source: 'name', transform: 'strtoupper')]
        public string $name = '',
    ) {
    }

    public static function create(): self
    {
        return new self();
    }
}
