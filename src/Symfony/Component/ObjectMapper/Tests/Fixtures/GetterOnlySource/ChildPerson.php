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

#[Map(target: ChildContact::class, transform: [ChildContact::class, 'create'])]
class ChildPerson
{
    public function getFullName(): string
    {
        return 'Ana Novak';
    }
}
