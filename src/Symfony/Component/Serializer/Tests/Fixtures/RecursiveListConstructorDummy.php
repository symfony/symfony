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

class RecursiveListConstructorDummy
{
    public static $constructed = 0;

    /**
     * @var array<int, RecursiveListConstructorDummy>
     */
    public $children;

    /**
     * @var string
     */
    public $name;

    /**
     * @param array<int, RecursiveListConstructorDummy> $children
     */
    public function __construct(array $children, string $name)
    {
        ++self::$constructed;

        $this->children = $children;
        $this->name = $name;
    }
}
