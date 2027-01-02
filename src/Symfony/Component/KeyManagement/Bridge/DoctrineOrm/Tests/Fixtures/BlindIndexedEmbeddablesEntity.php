<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Tests\Fixtures;

use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Embedded;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\GeneratedValue;
use Doctrine\ORM\Mapping\Id;

#[Entity]
class BlindIndexedEmbeddablesEntity
{
    #[Id, Column(type: 'integer'), GeneratedValue]
    public ?int $id = null;

    #[Embedded(class: BlindIndexedContact::class)]
    public BlindIndexedContact $contact;

    #[Embedded(class: BlindIndexedContact::class)]
    public BlindIndexedContact $billing;
}
