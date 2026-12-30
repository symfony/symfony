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

abstract class BaseProperties
{
    public array $list = ['base'];
    public protected(set) array $protectedList = [];

    public function appendTo(self $other): void
    {
        $other->protectedList[] = 'appended';
    }
}
