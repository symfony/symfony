<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyAccess\Tests\Fixtures;

class UnreferenceableArrays
{
    public private(set) array $withSetter = ['foo' => ['bar' => 1]];
    public array $withSetHook = ['foo' => ['bar' => 1]] { set => array_change_key_case($value); }
    public private(set) array $notWritable = ['foo' => ['bar' => 1]];
    public private(set) array $withReferenceHook = ['foo' => ['bar' => 1]] { &get => $this->withReferenceHook; }

    public function setWithSetter(array $withSetter): void
    {
        $this->withSetter = $withSetter;
    }
}
