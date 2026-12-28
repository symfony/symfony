<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\PropertyInfo\Tests\Fixtures;

class ConstructorDummyWithUntypedParams
{
    /**
     * @param              $name  The type is not repeated here
     * @param (FILTER_*)   $flags The syntax of this type is not valid
     * @param list<string> $tags
     */
    public function __construct(
        public string $name,
        public int $flags,
        public array $tags,
    ) {
    }
}
