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

interface PropertiesInterface
{
    public array $list { get; set; }
    public int $number { get; }
    public int $readOnly { get; }
    public int $privateSet { get; }
    public int $protectedSet { get; }
    public int $getHook { get; }
    public int $setHook { get; set; }
}
