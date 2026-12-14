<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\RecursionCacheMultiTarget;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: NodeTarget::class)]
#[Map(target: NodeSummaryTarget::class)]
class NodeSource
{
    public string $name = 'root';
    public ?NodeChildSource $child = null;
}
