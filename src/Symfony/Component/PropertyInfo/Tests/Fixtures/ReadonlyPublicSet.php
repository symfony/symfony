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

class ReadonlyPublicSet
{
    public(set) readonly string $publicSet;
    public readonly string $public;
    public private(set) readonly string $privateSet;

    public function __construct(
        public(set) readonly string $promotedPublicSet,
        public readonly string $promoted,
    ) {
    }
}
