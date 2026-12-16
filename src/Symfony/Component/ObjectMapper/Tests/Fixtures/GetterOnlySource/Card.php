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

#[Map(source: Owner::class, transform: [self::class, 'create'])]
class Card
{
    public function __construct(
        public ?Contact $contact = null,
    ) {
    }

    public static function create(): self
    {
        return new self();
    }
}
