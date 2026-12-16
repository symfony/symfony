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
class MagicAccount
{
    public string $name = 'Ana';

    public function __isset(string $name): bool
    {
        return 'reference' === $name;
    }

    public function __get(string $name): mixed
    {
        throw new \LogicException('The account is not saved yet.');
    }
}
