<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\TargetClassConstructorArgument;

use Symfony\Component\ObjectMapper\Attribute\Map;
use Symfony\Component\ObjectMapper\Condition\TargetClass;

#[Map(target: AllowedTarget::class)]
#[Map(target: GuardedTarget::class)]
class Source
{
    #[Map(if: new TargetClass(AllowedTarget::class))]
    public string $value = 'source';
}
