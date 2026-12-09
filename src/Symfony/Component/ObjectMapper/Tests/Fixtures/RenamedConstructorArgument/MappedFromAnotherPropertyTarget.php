<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\RenamedConstructorArgument;

use Symfony\Component\ObjectMapper\Attribute\Map;

class MappedFromAnotherPropertyTarget
{
    public function __construct(
        #[Map(source: 'other')]
        public string $secret = 'default',
    ) {
    }
}
