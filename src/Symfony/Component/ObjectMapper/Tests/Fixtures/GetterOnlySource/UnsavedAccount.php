<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\GetterOnlySource;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Account::class, transform: [Account::class, 'create'])]
class UnsavedAccount
{
    public string $name = 'Ana';

    public function getId(): int
    {
        throw new \LogicException('The account is not saved yet.');
    }

    public function getReference(): string
    {
        throw new \LogicException('The account is not saved yet.');
    }
}
