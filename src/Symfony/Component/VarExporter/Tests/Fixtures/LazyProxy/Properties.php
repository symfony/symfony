<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarExporter\Tests\Fixtures\LazyProxy;

class Properties extends AbstractProperties
{
    public array $list = ['real'];
    public int $number = 123;
    public readonly int $readOnly;
    public private(set) int $privateSet = 2;
    public protected(set) int $protectedSet = 3;
    public int $getHook { get => 4; }
    public int $setHook = 5 { set => $value; }
    public protected(set) int $undeclared = 6;

    public function __construct()
    {
        $this->readOnly = 1;
    }
}
