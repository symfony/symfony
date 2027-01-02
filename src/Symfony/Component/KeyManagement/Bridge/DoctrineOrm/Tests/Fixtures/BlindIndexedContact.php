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
use Doctrine\ORM\Mapping\Embeddable;
use Doctrine\ORM\Mapping\Embedded;
use Symfony\Component\KeyManagement\Bridge\DoctrineOrm\Attribute\BlindIndexed;

#[Embeddable]
class BlindIndexedContact
{
    #[Column(type: 'string', nullable: true)]
    public ?string $email = null;

    #[Column(type: 'string', nullable: true)]
    #[BlindIndexed('email', 'email')]
    public ?string $emailIndex = null;

    #[Embedded(class: BlindIndexedBankAccount::class)]
    public ?BlindIndexedBankAccount $bankAccount = null;
}
