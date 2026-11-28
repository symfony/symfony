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

#[Map(source: Parcel::class, transform: [self::class, 'create'])]
class ParcelView
{
    #[Map(source: 'label')]
    public string $name = '';

    public static function create(): self
    {
        return new self();
    }
}
