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

class SecretPerson
{
    private string $secret = 'Ana Smith';

    public function getFullName(): string
    {
        throw new \LogicException('The getter is not used.');
    }
}
