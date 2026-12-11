<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Fixtures;

class RecursiveVariadicConstructorDummy
{
    public static $constructed = 0;

    /**
     * @var string
     */
    public $name;

    /**
     * @var RecursiveVariadicConstructorDummy[]
     */
    public $children;

    public function __construct(string $name, RecursiveVariadicConstructorDummy ...$children)
    {
        ++self::$constructed;

        $this->name = $name;
        $this->children = $children;
    }
}
