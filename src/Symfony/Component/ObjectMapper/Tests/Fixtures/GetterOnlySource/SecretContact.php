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

#[Map(source: SecretPerson::class, transform: [self::class, 'create'])]
class SecretContact
{
    public function __construct(
        #[Map(source: 'secret')]
        public string $fullName = '',
    ) {
    }

    public static function create(): self
    {
        return new self('unknown');
    }
}
