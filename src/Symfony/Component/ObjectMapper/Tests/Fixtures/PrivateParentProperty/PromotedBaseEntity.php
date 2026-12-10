<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\PrivateParentProperty;

class PromotedBaseEntity
{
    public function __construct(
        private ChildEntityDto $entity,
    ) {
    }

    public function getEntity(): ChildEntityDto
    {
        return $this->entity;
    }
}
