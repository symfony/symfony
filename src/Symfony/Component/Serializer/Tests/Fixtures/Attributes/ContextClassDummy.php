<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Fixtures\Attributes;

use Symfony\Component\Serializer\Attribute\Context;

#[Context(['foo' => 'value'])]
#[Context(context: ['foo' => 'value_for_group_a'], groups: ['a'])]
#[Context(normalizationContext: ['bar' => 'value_for_group_b'], groups: ['b'])]
class ContextClassDummy
{
    public $foo;

    #[Context(context: ['foo' => 'property_value_for_group_a'], groups: ['a'])]
    public $bar;
}
