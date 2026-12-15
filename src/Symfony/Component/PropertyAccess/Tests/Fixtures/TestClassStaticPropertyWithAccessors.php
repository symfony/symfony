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

class TestClassStaticPropertyWithAccessors
{
    public static string $staticProperty = 'static';
    public array $written = [];

    public function getStaticProperty(): string
    {
        return 'from-getter';
    }

    public function setStaticProperty(string $value): void
    {
        $this->written[] = $value;
    }
}
