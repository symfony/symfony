<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\VirtualProxySource;

use Symfony\Component\ObjectMapper\Attribute\Map;

class Country
{
    #[Map(target: 'label')]
    public string $name = 'France';
    public ?string $code = 'FR';
    public string $region;
}
