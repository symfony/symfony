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

#[Map(target: Pin::class)]
class PinInput
{
    public CoordinatesInput $coordinates;

    public function __construct()
    {
        $this->coordinates = new CoordinatesInput();
    }
}
