<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Dummy;

use Symfony\Component\Serializer\Attribute\Unwrapped;

class DummyClassWithUnwrapped
{
    #[Unwrapped(prefix: 'child_')]
    public DummyClassTwo $child;
}
