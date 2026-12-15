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

class TestClassStaticPropertyWithMagicMethods
{
    public static string $staticProperty = 'static';
    public array $written = [];

    public function __get(string $name): mixed
    {
        return 'from-magic';
    }

    public function __set(string $name, mixed $value): void
    {
        $this->written[] = $value;
    }
}
