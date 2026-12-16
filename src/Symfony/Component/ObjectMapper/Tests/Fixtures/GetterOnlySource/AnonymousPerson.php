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

#[Map(target: Contact::class, transform: [Contact::class, 'create'])]
class AnonymousPerson
{
    #[Map(target: 'fullName', if: false)]
    public string $name = 'Ana Smith';

    public function getFullName(): string
    {
        throw new \LogicException('The getter is not used.');
    }
}
