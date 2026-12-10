<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\RepeatedMap;

use Symfony\Component\ObjectMapper\Attribute\Map;

#[Map(target: Profile::class)]
#[Map(target: ReadonlyProfile::class)]
#[Map(target: InheritedReadonlyProfile::class)]
class Contact
{
    public function __construct(
        public string $email = 'jane@example.com',
        public ?Identity $owner = null,
    ) {
    }
}
