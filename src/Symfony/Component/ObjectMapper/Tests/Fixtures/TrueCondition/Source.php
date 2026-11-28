<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\TrueCondition;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Target::class, if: true)]
class Source
{
    #[Map(if: true)]
    public string $name = 'test';
}
